<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Domain\Common\Models\Address;
use App\Domain\Orders\Services\OrderCostBreakdownService;
use App\Infrastructure\Payments\Paystack\PaystackService;
use App\Infrastructure\Payments\Stripe\StripeCheckoutService;
use App\Models\Cart;
use App\Models\Customer;
use App\Models\GiftCard;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderShipping;
use App\Models\Payment;
use App\Services\AbandonedCartService;
use App\Services\Cart\CartIdentityService;
use App\Services\Checkout\CheckoutDestinationResolver;
use App\Services\Checkout\CheckoutQuote;
use App\Services\Checkout\CheckoutQuoteException;
use App\Services\Checkout\CheckoutQuoteService;
use App\Services\Checkout\OrderMoneySnapshot;
use App\Services\Currency\CurrencyConversionService;
use App\Support\StorefrontMarket;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class PaystackController extends Controller
{
    public function __construct(
        private readonly PaystackService $paystackService,
        private readonly CurrencyConversionService $currencyConversionService,
        private readonly CheckoutQuoteService $checkoutQuoteService,
        private readonly CheckoutDestinationResolver $destinationResolver,
        private readonly OrderMoneySnapshot $orderMoneySnapshot,
    ) {}

    /**
     * STEP 1: Initialize payment from the server-authoritative checkout quote.
     */
    public function initialize(Request $request): JsonResponse
    {
        $customer = auth('customer')->user();

        $validator = Validator::make(
            $request->all(),
            array_merge([
                'payment_method' => ['required', 'string', 'in:card,mobile_money,bank_transfer'],
                'email' => ['required', 'email'],
                'phone' => [filled(request('address_id')) ? 'nullable' : 'required', 'string', 'max:30'],
                'mobile_provider' => ['nullable', 'string', 'max:50'],
                'accept_terms' => ['sometimes', 'accepted'],
            ], $this->addressValidationRules($customer?->id)),
            [
                'address_id.required' => 'Please select a shipping address before continuing.',
                'line1.required' => 'Shipping address line 1 is required.',
                'city.required' => 'Shipping city is required.',
                'country.required' => 'Shipping country is required.',
                'phone.required' => 'Shipping phone number is required.',
            ]
        );

        if ($validator->fails()) {
            return response()->json([
                'status' => false,
                'errors' => $validator->errors(),
                'message' => $validator->errors()->first() ?: 'A valid shipping address is required before payment.',
            ], 422);
        }

        try {
            $destination = $this->destinationResolver->resolve($request, $customer);
            $market = StorefrontMarket::marketForCountryOrFail($destination['country']);

            if (! StorefrontMarket::checkoutEnabledForMarket($market)) {
                return response()->json([
                    'status' => false,
                    'message' => 'Checkout is not available for this destination yet.',
                ], 422);
            }

            if (! $customer && ! StorefrontMarket::guestCheckoutAllowed($market)) {
                return response()->json([
                    'status' => false,
                    'message' => __('Please log in to proceed to checkout.'),
                ], 401);
            }

            $cart = $this->resolveCart($customer?->id);

            if (! $cart || $cart->items()->count() === 0) {
                return response()->json([
                    'status' => false,
                    'message' => 'Your cart is empty.',
                ], 422);
            }

            $quote = $this->checkoutQuoteService->quote($cart, $destination, $customer);

            $isUae = $market === StorefrontMarket::UAE;
            $expectedCurrency = $isUae ? 'AED' : PaystackService::SUPPORTED_CURRENCY;

            if ($quote->currency !== $expectedCurrency) {
                return response()->json([
                    'status' => false,
                    'message' => 'The payment provider does not support this market currency.',
                ], 422);
            }

            if ($isUae && $request->input('payment_method') !== 'card') {
                return response()->json([
                    'status' => false,
                    'message' => 'UAE checkout currently supports card payments only.',
                ], 422);
            }

            $address = $this->resolveShippingAddress($request, $customer?->id);

            $isOfflineTransfer = ! $isUae && $request->input('payment_method') === 'bank_transfer';

            [$order, $payment, $orderAmount, $giftCardDeduction, $result] = DB::transaction(function () use ($request, $customer, $quote, $address, $isUae, $isOfflineTransfer): array {
                [$giftCard, $giftCardDeduction, $giftCardDeductionInGiftCurrency] = $this->giftCardDeduction($customer, $quote);

                $orderMoney = $this->orderMoneySnapshot->fromQuote($quote, $giftCardDeduction);
                $orderAmount = (float) $orderMoney['grand_total'];

                if ($orderAmount < 1) {
                    throw new CheckoutQuoteException('The gift card covers the full order; no card payment is required.');
                }

                if ($giftCard !== null && $giftCardDeductionInGiftCurrency > 0) {
                    $giftCard->decrement('balance', $giftCardDeductionInGiftCurrency);

                    if ((float) $giftCard->balance <= 0) {
                        $giftCard->update(['status' => 'redeemed']);
                    }
                }

                $order = Order::createWithGeneratedNumber([
                    'customer_id' => $customer?->id,
                    'guest_name' => $customer ? null : trim(implode(' ', array_filter([
                        (string) $request->input('first_name', ''),
                        (string) $request->input('last_name', ''),
                    ]))),
                    'guest_phone' => $customer ? null : (string) $request->input('phone', ''),
                    'is_guest' => ! $customer,
                    'email' => (string) $request->email,
                    'locale' => app()->getLocale(),
                    'status' => 'pending',
                    'payment_status' => 'pending',
                    ...$orderMoney,
                    'subtotal' => $quote->subtotal,
                    'shipping_total' => $quote->shippingTotal,
                    'shipping_total_estimated' => $quote->shippingTotal,
                    'tax_total' => $quote->taxTotal,
                    'discount_total' => $quote->discountTotal,
                    'gift_card_amount' => $giftCardDeduction > 0 ? $giftCardDeduction : null,
                    'discount_snapshot' => $quote->discountSnapshot,
                    'discount_source' => $quote->discountSource,
                    'shipping_address_id' => $address->id,
                    'billing_address_id' => $address->id,
                    'shipping_method' => 'standard',
                    'delivery_notes' => $request->input('delivery_notes'),
                    'coupon_code' => $quote->couponCode,
                    'placed_at' => now(),
                ]);

                foreach ($quote->lines as $line) {
                    OrderItem::create([
                        'order_id' => $order->id,
                        'product_variant_id' => $line->variantId,
                        'fulfillment_provider_id' => $line->fulfillmentProviderId,
                        'supplier_product_id' => $line->supplierProductId,
                        'fulfillment_status' => 'pending',
                        'quantity' => $line->quantity,
                        'unit_price' => $line->unitPrice,
                        'total' => $line->total,
                        'source_sku' => $line->sourceSku,
                        'snapshot' => $line->snapshot,
                        'meta' => array_merge($line->meta, [
                            'coupon_code' => $quote->couponCode,
                            'cart_item_id' => $line->cartItemId,
                        ]),
                    ]);
                }

                foreach ($quote->shippingLines as $shippingLine) {
                    OrderShipping::create([
                        'order_id' => $order->id,
                        'name' => $shippingLine['name'] ?? null,
                        'price' => $shippingLine['price'] ?? 0,
                        'total_postage_fee' => $shippingLine['total_postage_fee'] ?? 0,
                        'aging' => $shippingLine['aging'] ?? null,
                        'fulfillment_provider_id' => $shippingLine['fulfillment_provider_id'] ?? null,
                    ]);
                }

                app(OrderCostBreakdownService::class)->recalculate($order);

                if ($giftCard !== null && $giftCardDeduction > 0) {
                    $order->giftCards()->attach($giftCard->id, ['amount_applied' => $giftCardDeduction]);
                }

                $payment = Payment::create([
                    'order_id' => $order->id,
                    'provider' => $isUae ? 'stripe' : ($isOfflineTransfer ? 'bank_transfer' : 'paystack'),
                    'status' => 'pending',
                    'provider_reference' => $isUae || $isOfflineTransfer ? null : 'pstk_'.Str::random(24),
                    'amount' => $order->grand_total,
                    'currency' => $order->currency,
                    'meta' => [
                        'storefront' => true,
                        'payment_method' => $request->input('payment_method'),
                        'mobile_provider' => $request->input('mobile_provider'),
                        'gift_card_amount' => $giftCardDeduction,
                        'quote' => $quote->toArray(),
                    ],
                ]);

                if ($isUae) {
                    $result = app(StripeCheckoutService::class)->createCheckoutSession(
                        $order,
                        $payment,
                        (string) $request->email,
                        route('stripe.checkout.success').'?session_id={CHECKOUT_SESSION_ID}',
                        route('orders.confirmation', ['number' => $order->number]),
                    );

                    $payment->forceFill([
                        'provider_reference' => $result['id'],
                        'meta' => array_merge(is_array($payment->meta) ? $payment->meta : [], [
                            'stripe_checkout' => $result,
                        ]),
                    ])->save();
                    $result = [
                        'authorization_url' => $result['url'],
                        'reference' => $result['id'],
                    ];
                } elseif ($isOfflineTransfer) {
                    $result = [
                        'authorization_url' => route('orders.confirmation', ['number' => $order->number]),
                        'reference' => null,
                    ];
                } else {
                    $result = $this->paystackService->initializeTransaction(
                        $order,
                        $payment,
                        (string) $request->email,
                        (string) ($request->input('first_name') ?: $request->email)
                    );
                }

                return [$order, $payment, $orderAmount, $giftCardDeduction, $result];
            });

            session()->forget('cart_gift_card');

            Log::info('Storefront checkout initialized from authoritative quote', [
                'order_id' => $order->id,
                'order_number' => $order->number,
                'market' => $quote->market,
                'currency' => $quote->currency,
                'provider' => $payment->provider,
                'grand_total' => $quote->grandTotal,
                'gift_card_amount' => $giftCardDeduction,
                'payment_amount' => $orderAmount,
            ]);

            return response()->json([
                'status' => true,
                'data' => [
                    'authorization_url' => $result['authorization_url'],
                    'reference' => $result['reference'],
                ],
            ]);
        } catch (CheckoutQuoteException|\InvalidArgumentException $e) {
            if ($e->getCode() === CheckoutQuoteException::COUPON_USED) {
                session()->forget('cart_coupon');
                $cart->update(['applied_coupon_code' => null, 'applied_coupon_data' => null]);
            }

            return response()->json([
                'status' => false,
                'message' => $e->getMessage(),
            ], 422);
        } catch (\Throwable $e) {
            Log::error('Storefront payment initialization failed', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            return response()->json([
                'status' => false,
                'message' => 'Payment could not be initialized. Please try again.',
            ], 500);
        }
    }

    private function resolveCart(?int $customerId): ?Cart
    {
        if ($customerId === null) {
            return app(CartIdentityService::class)->resolveCart(request());
        }

        return Cart::query()
            ->where('user_id', $customerId)
            ->latest('id')
            ->first();
    }

    /**
     * @return array{0:?GiftCard,1:float,2:float}
     */
    private function giftCardDeduction(?Customer $customer, CheckoutQuote $quote): array
    {
        $appliedGiftCard = session('cart_gift_card');

        if (! $appliedGiftCard || ! $customer) {
            return [null, 0.0, 0.0];
        }

        $giftCard = GiftCard::query()
            ->where('customer_id', $customer->id)
            ->lockForUpdate()
            ->find($appliedGiftCard['id'] ?? null);

        if (! $giftCard || $giftCard->status !== 'active' || (float) $giftCard->balance <= 0) {
            session()->forget('cart_gift_card');

            return [null, 0.0, 0.0];
        }

        $giftCurrency = strtoupper((string) ($giftCard->currency ?: 'USD'));

        $requestedInGiftCurrency = min(
            (float) ($appliedGiftCard['amount'] ?? 0),
            (float) $giftCard->balance
        );

        $requestedInQuoteCurrency = $this->convertMoney($requestedInGiftCurrency, $giftCurrency, $quote->currency);
        $availableInQuoteCurrency = $this->convertMoney((float) $giftCard->balance, $giftCurrency, $quote->currency);

        $deductionInQuoteCurrency = min($requestedInQuoteCurrency, $availableInQuoteCurrency, $quote->grandTotal);
        $deductionInGiftCurrency = min(
            $this->convertMoney($deductionInQuoteCurrency, $quote->currency, $giftCurrency),
            (float) $giftCard->balance
        );

        $deductionInQuoteCurrency = min(
            $this->convertMoney($deductionInGiftCurrency, $giftCurrency, $quote->currency),
            $quote->grandTotal
        );

        return [$giftCard, $deductionInQuoteCurrency, $deductionInGiftCurrency];
    }

    private function convertMoney(float $amount, string $from, string $to): float
    {
        if ($amount <= 0) {
            return 0.0;
        }

        return (float) ($this->currencyConversionService->convertAmount($amount, $from, $to) ?? 0.0);
    }

    private function addressValidationRules(?int $customerId): array
    {
        if ($customerId !== null && filled(request('address_id'))) {
            return [
                'address_id' => [
                    'required',
                    'integer',
                    Rule::exists('addresses', 'id')->where(fn ($query) => $query->where('customer_id', $customerId)),
                ],
                'delivery_notes' => ['nullable', 'string', 'max:500'],
            ];
        }

        return [
            // Guest addresses belong to nobody, so a guest must never be able to name one.
            ...($customerId === null ? [
                'address_id' => ['prohibited'],
                'phone' => ['required', 'string', 'max:30', 'regex:/^\+?(?:[ ().-]*[0-9]){9,15}$/'],
            ] : []),
            'first_name' => ['required', 'string', 'max:120'],
            'last_name' => ['nullable', 'string', 'max:120'],
            'line1' => ['required', 'string', 'max:255'],
            'line2' => ['nullable', 'string', 'max:255'],
            'city' => ['required', 'string', 'max:120'],
            'state' => ['nullable', 'string', 'max:120'],
            'postal_code' => ['nullable', 'string', 'max:30'],
            'country' => ['required', 'string', 'size:2'],
            'delivery_notes' => ['nullable', 'string', 'max:500'],
        ];
    }

    private function resolveShippingAddress(Request $request, ?int $customerId): Address
    {
        $addressId = $request->integer('address_id');

        if ($addressId) {
            $address = Address::query()
                ->where('customer_id', $customerId)
                ->findOrFail($addressId);

            // If phone is provided in request, update the existing address
            if ($request->filled('phone') && $request->input('phone') !== $address->phone) {
                $address->update(['phone' => $request->input('phone')]);
            }

            return $address;
        }

        return Address::query()->create([
            'customer_id' => $customerId,
            'name' => trim(implode(' ', array_filter([
                (string) $request->input('first_name', ''),
                (string) $request->input('last_name', ''),
            ]))),
            'phone' => (string) $request->input('phone', ''),
            'line1' => (string) $request->input('line1', ''),
            'line2' => filled($request->input('line2')) ? (string) $request->input('line2') : null,
            'city' => (string) $request->input('city', ''),
            'state' => filled($request->input('state')) ? (string) $request->input('state') : null,
            'postal_code' => filled($request->input('postal_code')) ? (string) $request->input('postal_code') : null,
            'country' => strtoupper((string) $request->input('country', '')),
            'type' => 'shipping',
        ]);
    }

    private function clearCustomerCart(Payment $payment): void
    {
        $order = $payment->order;
        $customerId = $order?->customer_id;

        if (! $customerId) {
            return;
        }

        $cart = Cart::query()->where('user_id', $customerId)->first();
        if (! $cart) {
            return;
        }

        Log::info('Clearing customer cart after successful Paystack payment', [
            'reference' => $payment->provider_reference,
            'payment_id' => $payment->id,
            'order_id' => $order?->id,
            'customer_id' => $customerId,
            'cart_id' => $cart->id,
        ]);

        $cart->emptyCart();
        app(AbandonedCartService::class)->markRecovered();
    }
}

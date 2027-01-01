<?php

declare(strict_types=1);

namespace App\Http\Controllers\Storefront;

use App\Domain\Common\Models\Address;
use App\Domain\Orders\Services\OrderCostBreakdownService;
use App\Domain\Payments\PaymentService as DomainPaymentService;
use App\Domain\Products\Models\SupplierProduct;
use App\Http\Controllers\Controller;
use App\Http\Resources\User\CartResource;
use App\Models\Cart;
use App\Models\Customer;
use App\Models\GiftCard;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderShipping;
use App\Models\Payment;
use App\Models\SiteSetting;
use App\Services\AbandonedCartService;
use App\Services\Cart\CartIdentityService;
use App\Services\Checkout\CheckoutDestinationResolver;
use App\Services\Checkout\CheckoutQuoteException;
use App\Services\Checkout\CheckoutQuoteService;
use App\Services\Currency\CurrencyConversionService;
use App\Services\Currency\MarketMoneyService;
use App\Services\Pricing\MarketPriceContext;
use App\Services\User\UserPreferenceService;
use App\Support\StorefrontMarket;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use RuntimeException;
use Throwable;

class PaymentController extends Controller
{
    public function __construct(
        protected DomainPaymentService $paymentService,
    ) {}

    public function index($type, $id = null)
    {
        $customer = auth('customer')->user();

        if (! $customer && $type === 'cart') {
            // Signing in from checkout, by choice or because it is required, comes back here.
            redirect()->setIntendedUrl(route('checkout.index'));

            if (! StorefrontMarket::guestCheckoutAllowed(StorefrontMarket::currentMarket(request()))) {
                return redirect()->route('login')->with('status', __('Please log in to proceed to checkout.'));
            }
        }

        $item = $this->getItem($type, $id);
        if (! $item) {
            if ($type === 'cart') {
                return redirect()->route('products.index');
            }

            abort(404);
        }

        $defaultAddress = $customer?->addresses()
            ->orderByDesc('is_default')
            ->orderBy('id')
            ->first();

        $marketState = StorefrontMarket::resolveStorefrontState(request());
        $addressCountry = strtoupper(trim((string) ($defaultAddress?->country ?? '')));
        $initialCountry = in_array($addressCountry, ['CI', 'AE'], true)
            ? $addressCountry
            : ($marketState['country'] ?? null);
        $initialMarket = $initialCountry !== null
            ? StorefrontMarket::marketForCountry($initialCountry)
            : null;

        if ($initialCountry !== null) {
            app(MarketPriceContext::class)->setCountry($initialCountry);
        }

        $summery = [];
        $items = [];
        if ($item instanceof Cart) {
            $summery = $item->getSummery();
            $items = (CartResource::collection($item->items))->jsonSerialize();

            if ($initialMarket !== null) {
                $summery = $this->convertSummaryToMarket($summery, $initialMarket);
                $items = $this->convertItemsToMarket($items, $initialMarket);
            } else {
                $summery = $this->clearUnknownMarketAmounts($summery);
                $items = array_map(static function (array $line): array {
                    $line['price'] = null;
                    $line['compare_at_price'] = null;
                    $line['currency'] = null;

                    return $line;
                }, $items);
            }
        }

        $finalTotal = (float) ($summery['raw']['total'] ?? $summery['total'] ?? 0);

        $appliedGiftCard = session('cart_gift_card');
        $giftCardDeduction = 0;
        $giftCardData = null;
        if ($appliedGiftCard && $customer && $initialMarket === StorefrontMarket::CI) {
            $giftCard = GiftCard::find($appliedGiftCard['id']);
            if ($giftCard && $giftCard->status === 'active' && (float) $giftCard->balance > 0) {
                // Convert gift card from USD to XOF (store uses XOF for checkout)
                $giftCardUsd = (float) $appliedGiftCard['amount'];
                $giftCardXof = app(CurrencyConversionService::class)->convertAmount($giftCardUsd, 'USD', 'XOF') ?? $giftCardUsd;
                $giftCardDeduction = min($giftCardXof, max(0, $finalTotal));
                $giftCardData = [
                    'code' => $giftCard->code,
                    'amount' => $giftCardUsd,
                    'amount_xof' => $giftCardDeduction,
                ];
                $finalTotal = max(0, $finalTotal - $giftCardDeduction);
                // Update summery raw total so PaymentSummary reflects the reduced total
                $summery['total'] = $finalTotal;
                $summery['raw']['total'] = $finalTotal;
                $summery['gift_card'] = [
                    'code' => $giftCard->code,
                    'amount' => $giftCardDeduction,
                    'label' => 'Carte cadeau ('.$giftCard->code.')',
                ];
            } else {
                session()->forget('cart_gift_card');
            }
        }

        $addresses = $customer?->addresses()
            ->orderByDesc('is_default')
            ->orderBy('id')
            ->get() ?? collect();

        $settings = app(\App\Services\Markets\MarketSettingsService::class)->checkoutSettings(app(\App\Services\Pricing\MarketPriceContext::class)->market());

        return Inertia::render('Payments/Index', [
            'customer' => $customer,
            'defaultAddress' => $defaultAddress,
            'initialCountry' => $initialCountry,
            'addresses' => $addresses->map(fn ($address) => [
                'id' => $address->id,
                'name' => $address->name,
                'phone' => $address->phone,
                'line1' => $address->line1,
                'line2' => $address->line2,
                'city' => $address->city,
                'state' => $address->state,
                'postal_code' => $address->postal_code,
                'country' => $address->country,
                'is_default' => $address->is_default,
            ])->values()->all(),
            'type' => $type,
            'id' => $id,
            'summery' => $summery,
            'final_total' => $finalTotal,
            'gift_card' => $giftCardData,
            'gift_card_deduction' => $giftCardDeduction,
            'items' => $items,
            'successMessage' => session('success'),
            'errorMessage' => session('error'),
            'errors' => session('errors') ? session('errors')->toArray() : (object) [],
            'free_shipping_threshold' => (float) ($settings?->free_shipping_threshold ?? 0),
        ]);
    }

    public function quote(Request $request, $type = 'cart', $id = null)
    {
        $customer = auth('customer')->user();

        if (! $customer && ! StorefrontMarket::guestCheckoutAllowed(
            StorefrontMarket::marketForCountry((string) $request->input('country'))
        )) {
            return response()->json([
                'status' => false,
                'message' => 'Please log in to continue to checkout.',
            ], 401);
        }

        $cart = $this->getItem($type, $id);

        if (! ($cart instanceof Cart)) {
            return response()->json([
                'status' => false,
                'message' => 'Unsupported checkout type.',
            ], 422);
        }

        if ($cart->items->isEmpty()) {
            return response()->json([
                'status' => false,
                'message' => 'Your cart is empty.',
            ], 422);
        }

        $request->validate([
            // Guest addresses belong to nobody, so a guest must never be able to name one.
            'address_id' => $customer ? [
                'nullable',
                'integer',
                Rule::exists('addresses', 'id')->where(fn ($query) => $query->where('customer_id', $customer->id)),
            ] : ['prohibited'],
            'country' => ['required_without:address_id', 'nullable', 'string', 'size:2'],
            'state' => ['nullable', 'string', 'max:120'],
            'city' => ['nullable', 'string', 'max:120'],
            'postal_code' => ['nullable', 'string', 'max:30'],
        ]);

        try {
            $destination = app(CheckoutDestinationResolver::class)->resolve($request, $customer);
            $market = StorefrontMarket::marketForCountryOrFail($destination['country']);

            if (! StorefrontMarket::checkoutEnabledForMarket($market)) {
                return response()->json([
                    'status' => false,
                    'message' => 'Checkout is not available for this destination yet.',
                ], 422);
            }

            $quote = app(CheckoutQuoteService::class)->quote($cart, $destination, $customer);
            $quoteData = $quote->toArray();
            $giftCardDeduction = $customer && $market === StorefrontMarket::UAE
                ? $this->giftCardDeductionForQuote($customer, $quote->currency, $quote->grandTotal)
                : 0.0;
            $quoteData['gift_card_deduction'] = $giftCardDeduction;
            $quoteData['grand_total'] = round(max(0, $quote->grandTotal - $giftCardDeduction), 2);

            return response()->json([
                'status' => true,
                'data' => $quoteData,
            ]);
        } catch (CheckoutQuoteException|\InvalidArgumentException $e) {
            return response()->json([
                'status' => false,
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    private function giftCardDeductionForQuote(Customer $customer, string $currency, float $total): float
    {
        $applied = session('cart_gift_card');
        if (! is_array($applied) || empty($applied['id'])) {
            return 0.0;
        }

        $giftCard = GiftCard::query()
            ->where('customer_id', $customer->id)
            ->where('status', 'active')
            ->find($applied['id']);
        if (! $giftCard || (float) $giftCard->balance <= 0) {
            return 0.0;
        }

        $giftCurrency = strtoupper((string) ($giftCard->currency ?: 'USD'));
        $converter = app(CurrencyConversionService::class);
        $requestedGiftAmount = min((float) ($applied['amount'] ?? 0), (float) $giftCard->balance);
        $requested = (float) ($converter->convertAmount($requestedGiftAmount, $giftCurrency, $currency) ?? 0);
        $available = (float) ($converter->convertAmount((float) $giftCard->balance, $giftCurrency, $currency) ?? 0);
        $deduction = min($requested, $available, $total);
        $deductionInGiftCurrency = min(
            (float) ($converter->convertAmount($deduction, $currency, $giftCurrency) ?? 0),
            (float) $giftCard->balance,
        );

        return round(min(
            (float) ($converter->convertAmount($deductionInGiftCurrency, $giftCurrency, $currency) ?? 0),
            $total,
        ), 2);
    }

    public function checkout(Request $request, $type, $id = null)
    {
        $customer = auth('customer')->user();

        $cart = $this->getItem($type, $id);
        if (! ($cart instanceof Cart)) {
            return response()->json([
                'status' => false,
                'message' => 'Unsupported payment type',
            ], 422);
        }

        if (! $cart->items || ! $cart->items->count()) {
            return redirect()->route('products.index');
        }

        // Market-aware pricing (Phase 1 — UAE): pin the market BEFORE the cart
        // summary is computed so subtotal/shipping/order item snapshots all use
        // the same market. The destination mirrors the address that will
        // actually be created/used; session or ?country= alone never wins.
        $destinationCountry = $this->resolvePaymentDestinationCountry($request);
        if (StorefrontMarket::isUaeCountry($destinationCountry)) {
            return response()->json([
                'status' => false,
                'message' => 'UAE checkout must use the supported quote and payment initialization flow.',
            ], 422);
        }

        app(MarketPriceContext::class)->setCountry($destinationCountry);
        session()->put(StorefrontMarket::SESSION_KEY, $destinationCountry);

        $summery = $cart->getSummery();

        $extraValidationRules = $this->getItemValidationArray('cart');
        $request->validate(array_merge([
            'method' => 'required|in:card,mobile_money',
        ], $extraValidationRules));

        $method = (string) $request->input('method');

        session()->put('request_body', $request->all());

        try {
            $order = null;
            $payment = null;
            $init = null;

            DB::transaction(function () use ($customer, $cart, $summery, $request, $method, &$order, &$payment, &$init): void {
                $requestBody = (array) session()->get('request_body', []);

                $email = (string) ($requestBody['email'] ?? $customer->email ?? '');

                if ($email === '') {
                    throw new RuntimeException('Customer email missing for checkout.');
                }

                $isGuest = ! $customer;
                $addressId = $request->integer('address_id');
                $shippingAddress = $addressId && $customer
                    ? Address::query()
                        ->where('customer_id', $customer->id)
                        ->findOrFail($addressId)
                    : Address::query()->create([
                        'user_id' => null,
                        'customer_id' => $customer?->id,
                        'name' => trim(implode(' ', array_filter([
                            (string) ($requestBody['first_name'] ?? ''),
                            (string) ($requestBody['last_name'] ?? ''),
                        ]))),
                        'phone' => (string) ($requestBody['phone'] ?? ''),
                        'line1' => (string) ($requestBody['line1'] ?? ''),
                        'line2' => filled($requestBody['line2'] ?? null) ? (string) $requestBody['line2'] : null,
                        'city' => (string) ($requestBody['city'] ?? ''),
                        'state' => filled($requestBody['state'] ?? null) ? (string) $requestBody['state'] : null,
                        'postal_code' => filled($requestBody['postal_code'] ?? null) ? (string) $requestBody['postal_code'] : null,
                        'country' => strtoupper((string) ($requestBody['country'] ?? '')),
                        'type' => 'shipping',
                    ]);

                $coupon = $summery['coupon'] ?? null;
                $couponModel = $summery['coupon_model'] ?? null;
                $discountSnapshot = buildDiscountSnapshot(
                    $summery['discount'] ?? null,
                    $summery['discount_label'] ?? null,
                    $summery['discount_source'] ?? null,
                    is_array($coupon) ? $coupon : ($couponModel ? $couponModel->serializeCoupon() : null),
                    $summery['promotionDiscounts'] ?? null,
                    $cart[0]['currency'] ?? 'USD'
                );

                $order = Order::createWithGeneratedNumber([
                    'user_id' => null,
                    'customer_id' => $customer?->id,
                    'guest_name' => $isGuest ? trim(implode(' ', array_filter([$requestBody['first_name'] ?? '', $requestBody['last_name'] ?? '']))) : null,
                    'guest_phone' => $isGuest ? ($requestBody['phone'] ?? null) : null,
                    'is_guest' => $isGuest,
                    'email' => $email,
                    'locale' => app()->getLocale(),
                    'status' => 'pending',
                    'payment_status' => 'pending',
                    'currency' => $cart->items->first()?->variant['currency'] ?? 'USD',
                    'subtotal' => $summery['subtotal'] ?? null,
                    'shipping_total' => $summery['shippingTotal'] ?? null,
                    'shipping_total_estimated' => $summery['shippingTotal'] ?? null,
                    'tax_total' => $summery['tax_total'] ?? null,
                    'discount_total' => $summery['discount'] ?? null,
                    'grand_total' => $summery['total'] ?? null,
                    'discount_snapshot' => $discountSnapshot,
                    'discount_source' => $summery['discount_source'] ?? null,
                    'shipping_address_id' => $shippingAddress->id,
                    'billing_address_id' => $shippingAddress->id,
                    'shipping_method' => 'standard',
                    'delivery_notes' => $requestBody['delivery_notes'] ?? null,
                    'coupon_code' => is_array($coupon) ? ($coupon['code'] ?? null) : ($coupon?->code ?? null),
                    'placed_at' => now(),
                ]);

                $fallbackProvider = SiteSetting::query()->value('default_fulfillment_provider_id');
                $currencyConverter = app(CurrencyConversionService::class);
                $userCurrency = app(UserPreferenceService::class)->getPreferences()['currency'] ?? 'XOF';

                foreach ($cart->items as $line) {
                    $providerId = $line['fulfillment_provider_id'] ?? $fallbackProvider;

                    $supplierProduct = SupplierProduct::query()
                        ->where('product_variant_id', $line['variant_id'])
                        ->when($providerId, fn ($query) => $query->where('fulfillment_provider_id', $providerId))
                        ->first();

                    // Convert prices from USD to user's currency (XOF)
                    $unitPriceInUsd = $line->getSinglePrice();
                    try {
                        $unitPriceInUserCurrency = $currencyConverter->convertAmount($unitPriceInUsd, 'USD', $userCurrency);
                        if ($unitPriceInUserCurrency === null) {
                            \Log::warning('Currency conversion returned null in payment controller', [
                                'usd_price' => $unitPriceInUsd,
                                'target_currency' => $userCurrency,
                                'order_id' => $order->id,
                            ]);
                            $unitPriceInUserCurrency = $unitPriceInUsd;
                        }
                    } catch (Throwable $e) {
                        \Log::error('Currency conversion failed in payment controller', [
                            'usd_price' => $unitPriceInUsd,
                            'target_currency' => $userCurrency,
                            'error' => $e->getMessage(),
                            'order_id' => $order->id,
                        ]);
                        $unitPriceInUserCurrency = $unitPriceInUsd;
                    }
                    $totalInUserCurrency = $unitPriceInUserCurrency * $line['quantity'];

                    OrderItem::create([
                        'order_id' => $order->id,
                        'product_variant_id' => $line['variant_id'],
                        'fulfillment_provider_id' => $providerId,
                        'supplier_product_id' => $supplierProduct?->id,
                        'fulfillment_status' => 'pending',
                        'quantity' => $line['quantity'],
                        'unit_price' => $unitPriceInUserCurrency,
                        'total' => $totalInUserCurrency,
                        'source_sku' => $supplierProduct?->external_sku ?? $line->variant?->sku,
                        'snapshot' => [
                            'name' => $line?->product['name'] ?? null,
                            'variant' => $line?->variant['title'] ?? null,
                            'supplier_type' => $line->product?->supplier_type,
                        ],
                        'meta' => [
                            'media' => $line['media'] ?? null,
                            'coupon_code' => is_array($coupon) ? ($coupon['code'] ?? null) : ($coupon?->code ?? null),
                            'supplier_type' => $line->product?->supplier_type,
                            'supplier_product_id' => $supplierProduct?->id,
                            'external_product_id' => $supplierProduct?->external_product_id,
                            'external_sku' => $supplierProduct?->external_sku,
                        ],
                    ]);
                }

                app(OrderCostBreakdownService::class)->recalculate($order);

                foreach ($cart->shippings as $shipping) {
                    $shippingArr = $shipping->toArray();
                    $shippingArr['order_id'] = $order->id;
                    $shippingArr['name'] = $shippingArr['logistic_name'] ?? null;
                    $shippingArr['price'] = $shippingArr['logistic_price'] ?? null;
                    OrderShipping::query()->create($shippingArr);
                }

                // KoraPay payment provider (commented out - using Paystack instead)
                /*
                $payment = Payment::query()->create([
                    'order_id' => $order->id,
                    'provider' => 'korapay',
                    'status' => 'pending',
                    'provider_reference' => null,
                    'amount' => (float) ($order->grand_total ?? 0),
                    'currency' => (string) ($order->currency ?? 'USD'),
                    'meta' => [
                        'storefront' => true,
                        'request' => $requestBody,
                    ],
                ]);

                // Use a stable return endpoint. The redirect handler resolves the order by Korapay reference anyway.
                // This avoids provider-side issues with dynamic redirect URLs.
                $returnUrl = route('pay.redirect', ['type' => 'cart']);

                $init = $this->paymentService->initializeKorapay(
                    order: $order,
                    payment: $payment,
                    customer: [
                        'email' => $customer->email,
                        'name' => $customer->name,
                    ],
                    method: $method,
                    returnUrl: $returnUrl,
                );
                */

                // Paystack payment provider
                $payment = Payment::query()->create([
                    'order_id' => $order->id,
                    'provider' => 'paystack',
                    'status' => 'pending',
                    'provider_reference' => null,
                    'amount' => (float) ($order->grand_total ?? 0),
                    'currency' => (string) ($order->currency ?? 'USD'),
                    'meta' => [
                        'storefront' => true,
                        'request' => $requestBody,
                    ],
                ]);

                // Use a stable return endpoint. The redirect handler resolves the order by Paystack reference anyway.
                // This avoids provider-side issues with dynamic redirect URLs.
                $returnUrl = route('pay.redirect', ['type' => 'cart']);

                Log::info('Paystack initialization attempt', [
                    'order_id' => $order->id,
                    'order_number' => $order->number,
                    'amount' => $order->grand_total,
                    'currency' => $order->currency,
                    'payment_method' => $method,
                ]);

                $init = $this->paymentService->initializePaystack(
                    order: $order,
                    payment: $payment,
                    customer: [
                        'email' => $customer->email,
                        'name' => $customer->name,
                    ],
                    method: $method,
                    returnUrl: $returnUrl,
                );

                Log::info('Paystack initialization successful', [
                    'reference' => $init['reference'] ?? null,
                    'authorization_url' => $init['authorization_url'] ?? null,
                ]);
            });

            return response()->json([
                'status' => true,
                'data' => [
                    'redirect' => $init['authorization_url'] ?? $init['checkout_url'] ?? null,
                    'reference' => $init['reference'] ?? null,
                    'order_id' => $order?->id,
                    'order_number' => $order?->number,
                ],
            ]);
        } catch (Throwable $e) {
            Log::error('Storefront checkout failed', [
                'error' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
                'trace' => $e->getTraceAsString(),
                'request_data' => $request->all(),
            ]);

            return response()->json([
                'status' => false,
                'message' => 'Checkout failed: '.$e->getMessage(),
            ], 422);
        }
    }

    /**
     * Resolve the authoritative destination country for order creation.
     *
     * It mirrors the address that checkout will actually use: a saved address
     * first, then the submitted shipping country, then the checkout payload
     * captured earlier in the session. Falls back to the default market (CI).
     * This guarantees the market can never be forced by ?country= or a stale
     * storefront session that disagrees with the real shipping country.
     */
    private function resolvePaymentDestinationCountry(Request $request): string
    {
        $customer = auth('customer')->user();
        $addressId = $request->integer('address_id');

        if ($customer && $addressId) {
            $addressCountry = strtoupper((string) (Address::query()
                ->where('customer_id', $customer->id)
                ->where('id', $addressId)
                ->value('country') ?? ''));

            if ($addressCountry !== '') {
                return $addressCountry;
            }
        }

        $submittedCountry = strtoupper(trim((string) $request->input('country', '')));
        if ($submittedCountry !== '') {
            return $submittedCountry;
        }

        $checkoutPayload = (array) session('request_body', []);
        $payloadCountry = strtoupper(trim((string) ($checkoutPayload['country'] ?? '')));
        if ($payloadCountry !== '') {
            return $payloadCountry;
        }

        return StorefrontMarket::defaultCountry();
    }

    public function redirect(Request $request, $type, $id = null)
    {
        $reference = (string) ($request->input('reference')
            ?? $request->input('payment_reference')
            ?? $request->input('transaction_reference')
            ?? $request->query('trxref')
            ?? '');

        if (! $reference) {
            abort(404);
        }

        // KoraPay provider check (commented out - using Paystack instead)
        /*
        $existing = Payment::query()
            ->where('provider', 'korapay')
            ->where('provider_reference', $reference)
            ->with('order')
            ->latest('id')
            ->first();
        */

        // Paystack provider check
        $existing = Payment::query()
            ->where('provider', 'paystack')
            ->where('provider_reference', $reference)
            ->with('order')
            ->latest('id')
            ->first();

        // Track redirects so we can distinguish "paid via webhook/verify but never redirected back".
        if ($existing) {
            $meta = is_array($existing->meta) ? $existing->meta : [];
            $meta['redirect_hit_at'] = now()->toISOString();
            $meta['redirect_payload'] = [
                'query' => $request->query(),
                'input' => $request->all(),
                'path' => $request->path(),
            ];
            $existing->forceFill(['meta' => $meta])->save();
        }

        if ($existing?->status === 'paid' && $existing?->order) {
            return redirect()->route('orders.confirmation', ['number' => $existing->order->number]);
        }

        // KoraPay verification (commented out - using Paystack instead)
        /*
        $payment = $this->paymentService->verifyKorapay($reference);
        */

        // Paystack verification
        $payment = $this->paymentService->verifyPaystack($reference);
        $order = $payment->order()->first();

        if ($payment->status === 'paid' && $order) {
            $customer = auth('customer')->user();
            if ($customer && (int) $order->customer_id === (int) $customer->id) {
                $cart = Cart::query()->where('user_id', $customer->id)->first();
                $cart?->emptyCart();
                app(AbandonedCartService::class)->markRecovered();
            }

            return redirect()->route('orders.confirmation', ['number' => $order->number]);
        }

        return redirect()->route('pay.index', ['type' => 'cart'])->with('error', 'Payment could not be confirmed.');
    }

    private function getItem($type, $id)
    {
        if ($type === 'cart') {
            $customer = auth('customer')->user();
            if (! $customer) {
                $cart = app(CartIdentityService::class)->resolveCart(request());

                return $cart?->items->isNotEmpty() ? $cart : null;
            }

            return Cart::query()
                ->where('user_id', $customer->id)
                ->with('items')
                ->first();
        }

        if ($type === 'order') {
            return Order::query()->findOrFail($id);
        }

        return null;
    }

    private function getItemValidationArray(string $type): array
    {
        if ($type !== 'cart') {
            return [];
        }

        $customerId = auth('customer')->id();
        $addressId = request()->get('address_id');
        if (filled($addressId)) {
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
            'email' => ['required', 'email'],
            'phone' => ['required', 'string', 'max:30'],
            'first_name' => ['required', 'string', 'max:120'],
            'last_name' => ['nullable', 'string', 'max:120'],
            'line1' => ['required', 'string', 'max:255'],
            'line2' => ['nullable', 'string', 'max:255'],
            'city' => ['required', 'string', 'max:120'],
            'state' => ['nullable', 'string', 'max:120'],
            'postal_code' => ['nullable', 'string', 'max:30'],
            'country' => ['required', 'string', 'max:2'],
            'delivery_notes' => ['nullable', 'string', 'max:500'],
        ];
    }

    private function convertSummaryToMarket(array $summary, string $market): array
    {
        $sourceCurrency = strtoupper((string) ($summary['currency'] ?? config('currency.base', 'USD')));
        $money = app(MarketMoneyService::class);
        $targetCurrency = $money->currencyForMarket($market);
        $decimals = $money->currencyMetadata($targetCurrency)['decimals'];
        $convert = fn (mixed $amount): float => $this->convertToMarketCurrency(
            $amount,
            $sourceCurrency,
            $market,
            $targetCurrency,
            $decimals,
        );

        foreach (['subtotal', 'shipping', 'shippingTotal', 'discount', 'tax_total', 'total'] as $key) {
            if (array_key_exists($key, $summary)) {
                $summary[$key] = $convert($summary[$key]);
            }
        }
        $summary['currency'] = $targetCurrency;

        if (isset($summary['raw']) && is_array($summary['raw'])) {
            foreach (['subtotal', 'shipping', 'discount', 'tax_total', 'total'] as $key) {
                if (array_key_exists($key, $summary['raw'])) {
                    $summary['raw'][$key] = $convert($summary['raw'][$key]);
                }
            }
            $summary['raw']['currency'] = $targetCurrency;
        }

        if (isset($summary['minimum_cart_requirement']) && is_array($summary['minimum_cart_requirement'])) {
            if (isset($summary['minimum_cart_requirement']['threshold'])) {
                $summary['minimum_cart_requirement']['threshold'] = $convert($summary['minimum_cart_requirement']['threshold']);
            }

            if (isset($summary['minimum_cart_requirement']['effective_total'])) {
                $summary['minimum_cart_requirement']['effective_total'] = $convert($summary['minimum_cart_requirement']['effective_total']);
            }

            $summary['minimum_cart_requirement']['message'] = null;
        }

        if (isset($summary['promotionDiscounts']) && is_array($summary['promotionDiscounts'])) {
            $summary['promotionDiscounts'] = array_map(function ($promotion) use ($convert) {
                if (! is_array($promotion)) {
                    return $promotion;
                }

                foreach (['amount', 'discount', 'value'] as $key) {
                    if (isset($promotion[$key]) && is_numeric($promotion[$key])) {
                        $promotion[$key] = $convert($promotion[$key]);
                    }
                }

                return $promotion;
            }, $summary['promotionDiscounts']);
        }

        if (isset($summary['appliedPromotions']) && is_array($summary['appliedPromotions'])) {
            $summary['appliedPromotions'] = array_map(function ($promotion) use ($convert) {
                if (! is_array($promotion)) {
                    return $promotion;
                }

                if (($promotion['value_type'] ?? null) === 'fixed' && isset($promotion['value']) && is_numeric($promotion['value'])) {
                    $promotion['value'] = $convert($promotion['value']);
                }

                return $promotion;
            }, $summary['appliedPromotions']);
        }

        return $summary;
    }

    private function convertItemsToMarket(array $items, string $market): array
    {
        $money = app(MarketMoneyService::class);
        $targetCurrency = $money->currencyForMarket($market);
        $decimals = $money->currencyMetadata($targetCurrency)['decimals'];

        return array_map(function ($item) use ($market, $targetCurrency, $decimals) {
            if (! is_array($item)) {
                return $item;
            }

            $sourceCurrency = strtoupper((string) ($item['currency'] ?? config('currency.base', 'USD')));
            $item['price'] = $this->convertToMarketCurrency($item['price'] ?? 0, $sourceCurrency, $market, $targetCurrency, $decimals);

            if (isset($item['compare_at_price']) && $item['compare_at_price'] !== null) {
                $item['compare_at_price'] = $this->convertToMarketCurrency($item['compare_at_price'], $sourceCurrency, $market, $targetCurrency, $decimals);
            }

            $item['currency'] = $targetCurrency;

            return $item;
        }, $items);
    }

    private function convertToMarketCurrency(
        float|int|string|null $amount,
        string $sourceCurrency,
        string $market,
        string $targetCurrency,
        int $decimals,
    ): float {
        if (! is_numeric($amount)) {
            return 0.0;
        }

        $amount = (float) $amount;
        $sourceCurrency = strtoupper(trim($sourceCurrency));

        if ($sourceCurrency === MarketMoneyService::BASE_CURRENCY) {
            $converted = app(MarketMoneyService::class)->convertFromUsd($amount, $market);
        } elseif ($sourceCurrency === $targetCurrency) {
            $converted = $amount;
        } else {
            $converted = app(CurrencyConversionService::class)->convertAmount($amount, $sourceCurrency, $targetCurrency);
        }

        return round((float) ($converted ?? $amount), $decimals);
    }

    private function clearUnknownMarketAmounts(array $summary): array
    {
        foreach (['subtotal', 'shipping', 'shippingTotal', 'discount', 'tax_total', 'total'] as $key) {
            if (array_key_exists($key, $summary)) {
                $summary[$key] = null;
            }
        }

        $summary['currency'] = null;

        if (isset($summary['raw']) && is_array($summary['raw'])) {
            foreach (['subtotal', 'shipping', 'discount', 'tax_total', 'total'] as $key) {
                if (array_key_exists($key, $summary['raw'])) {
                    $summary['raw'][$key] = null;
                }
            }
            $summary['raw']['currency'] = null;
        }

        return $summary;
    }
}

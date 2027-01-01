<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Mobile\V1;

use App\Domain\Common\Models\Address;
use App\Domain\Orders\Models\OrderAuditLog;
use App\Domain\Products\Models\ProductVariant;
use App\Domain\Products\Services\AliExpressProductImportService;
use App\Http\Requests\Api\Mobile\V1\Checkout\ConfirmRequest;
use App\Http\Requests\Api\Mobile\V1\Checkout\PreviewRequest;
use App\Http\Resources\Mobile\V1\CheckoutConfirmResource;
use App\Http\Resources\Mobile\V1\CheckoutPreviewResource;
use App\Models\Cart;
use App\Models\Coupon;
use App\Models\CouponRedemption;
use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderShipping;
use App\Models\Payment;
use App\Models\PromotionUsage;
use App\Models\SiteSetting;
use App\Services\CampaignManager;
use App\Services\Checkout\CheckoutQuote;
use App\Services\Checkout\CheckoutQuoteException;
use App\Services\Checkout\CheckoutQuoteService;
use App\Services\Checkout\OrderMoneySnapshot;
use App\Services\CartMinimumService;
use App\Services\Coupons\CouponValidator;
use App\Services\Currency\CurrencyConversionService;
use App\Services\Pricing\MarketPriceContext;
use App\Services\Promotions\PromotionEngine;
use App\Services\User\UserPreferenceService;
use App\Services\Cart\CartIdentityService;
use App\Support\StorefrontMarket;
use App\Support\ResolvesStorefrontVariantLabels;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class CheckoutController extends ApiController
{
    use ResolvesStorefrontVariantLabels;

    public function preview(PreviewRequest $request): JsonResponse
    {
        $cart = $this->resolveCart($request);
        $cartItems = $this->resolveCheckoutItems($cart, $request);
        if ($message = $this->validateAliExpressStockForCheckoutItems($cartItems, (string) $request->input('country', 'CN'))) {
            return $this->error($message, 422);
        }

        $destination = $this->resolveCheckoutDestination($request->only(['country']));
        $this->refuseGuestOutsideUae($request, StorefrontMarket::marketForCountry($destination['country']));
        try {
            $quote = app(CheckoutQuoteService::class)->quote($cart, $destination, $request->user(), $cartItems);
        } catch (CheckoutQuoteException $e) {
            return $this->error($e->getMessage(), 422);
        }

        $payload = $this->quotePreviewPayload($quote);

        return $this->success(new CheckoutPreviewResource($payload));
    }

    public function confirm(ConfirmRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $cart = $this->resolveCart($request);
        $cartItems = $this->resolveCheckoutItems($cart, $request);

        if ($cartItems->isEmpty()) {
            return $this->error('Cart is empty', 422);
        }

        // The submitted shipping country is authoritative for mobile checkout.
        // Pin it before pricing so cart totals, shipping, and the order-item
        // snapshot all use the same market (never the storefront selection).
        $destination = $this->resolveCheckoutDestination($validated);

        try {
            $market = StorefrontMarket::marketForCountryOrFail($destination['country']);
        } catch (\InvalidArgumentException $e) {
            return $this->error($e->getMessage(), 422);
        }

        $this->refuseGuestOutsideUae($request, $market);

        if (! StorefrontMarket::checkoutEnabledForMarket($market)) {
            return $this->error('Checkout is not available for this destination yet.', 422);
        }

        if ($message = $this->validateAliExpressStockForCheckoutItems($cartItems, $destination['country'])) {
            return $this->error($message, 422);
        }

        $customer = $request->user();
        $locale = app()->getLocale();

        try {
            $quote = app(CheckoutQuoteService::class)->quote($cart, $destination, $customer, $cartItems);
        } catch (CheckoutQuoteException $e) {
            return $this->error($e->getMessage(), 422);
        }

        $couponModel = $quote->couponCode ? Coupon::query()->where('code', $quote->couponCode)->first() : null;

        if ($market === StorefrontMarket::UAE && $couponModel && $quote->discountSource === 'coupon'
            && app(CouponValidator::class)->usedBefore($couponModel, $validated['email'], [$validated['phone']], $customer)) {
            return $this->error(__('Coupon already redeemed.'), 422);
        }

        $settings = app(\App\Services\Markets\MarketSettingsService::class)->checkoutSettings(app(\App\Services\Pricing\MarketPriceContext::class)->market());
        $taxIncluded = (bool) ($settings?->tax_included ?? false);

        [$order, $payment] = DB::transaction(function () use (
            $validated,
            $cartItems,
            $couponModel,
            $quote,
            $locale,
            $customer,
            $taxIncluded,
            $market
        ) {
            if ($customer && $customer->locale !== $locale) {
                $customer->update(['locale' => $locale]);
            }

            $shippingAddress = $this->createShippingAddress($validated, $customer);
            $order = $this->createOrder($validated, $shippingAddress, $quote, $locale, $customer);
            
            $this->createOrderItemsFromQuote($order, $quote);
            $this->createOrderShippingLines($order, $quote->shippingLines);
            
            app(\App\Domain\Orders\Services\OrderCostBreakdownService::class)->recalculate($order);
            
            $this->recordPromotionUsage($order, $quote->promotionDiscounts, $quote->subtotal, $quote->discountSource);
            $this->redeemCoupon($couponModel, $customer, $order, $quote->discountSource, $quote->discountTotal);
            
            $payment = $this->createPayment(
                $order,
                $market,
                $validated,
                $quote->couponCode ? ['code' => $quote->couponCode] : null,
                $taxIncluded
            );

            return [$order, $payment];
        });

        // The cart stays until the order is paid (ClearCustomerCartOnOrderPaid), so a cancelled payment loses nothing.
        return $this->created(new CheckoutConfirmResource([
            'order_number' => $order->number,
            'payment_reference' => $payment->provider_reference,
        ]));
    }

    private function createShippingAddress(array $validated, ?Customer $customer): Address
    {
        return Address::create([
            'user_id' => null,
            'customer_id' => $customer?->id,
            'name' => trim($validated['first_name'] . ' ' . ($validated['last_name'] ?? '')),
            'phone' => $validated['phone'],
            'line1' => $validated['line1'],
            'line2' => $validated['line2'] ?? null,
            'city' => $validated['city'],
            'state' => $validated['state'] ?? null,
            'postal_code' => $validated['postal_code'] ?? null,
            'country' => strtoupper($validated['country']),
            'type' => 'shipping',
        ]);
    }

    private function createOrder(
        array $validated,
        Address $shippingAddress,
        CheckoutQuote $quote,
        string $locale,
        ?Customer $customer
    ): Order {
        return Order::createWithGeneratedNumber([
            'user_id' => null,
            'customer_id' => $customer?->id,
            'guest_name' => $customer ? null : $shippingAddress->name,
            'guest_phone' => $customer ? null : $validated['phone'],
            'is_guest' => ! $customer,
            'email' => $validated['email'],
            'locale' => $locale,
            'status' => 'pending',
            'payment_status' => 'unpaid',
            ...app(OrderMoneySnapshot::class)->fromQuote($quote),
            'subtotal' => $quote->subtotal,
            'shipping_total' => $quote->shippingTotal,
            'shipping_total_estimated' => $quote->shippingTotal,
            'tax_total' => $quote->taxTotal,
            'discount_total' => $quote->discountTotal,
            'discount_snapshot' => $quote->discountSnapshot,
            'discount_source' => $quote->discountSource,
            'shipping_address_id' => $shippingAddress->id,
            'billing_address_id' => $shippingAddress->id,
            'shipping_method' => 'standard',
            'delivery_notes' => $validated['delivery_notes'] ?? null,
            'coupon_code' => $quote->couponCode,
            'placed_at' => now(),
        ]);
    }

    private function createOrderItemsFromQuote(Order $order, CheckoutQuote $quote): void
    {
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
                'meta' => array_merge($line->meta, ['coupon_code' => $quote->couponCode, 'cart_item_id' => $line->cartItemId]),
            ]);
        }
    }

    private function quotePreviewPayload(CheckoutQuote $quote): array
    {
        return [
            'subtotal' => $quote->subtotal,
            'shipping' => $quote->shippingTotal,
            'discount' => $quote->discountTotal,
            'tax' => $quote->taxTotal,
            'total' => $quote->grandTotal,
            'currency' => $quote->currency,
            'applied_promotions' => $quote->promotionDiscounts,
            'minimum_cart_requirement' => null,
        ];
    }

    private function createOrderItems(Order $order, $cartItems, array $pricing, ?array $coupon): void
    {
        $fallbackProvider = SiteSetting::query()->value('default_fulfillment_provider_id');
        $currencyConverter = app(CurrencyConversionService::class);
        $userCurrency = (string) ($pricing['currency'] ?? 'XOF');

        foreach ($cartItems as $line) {
            $providerId = $line['fulfillment_provider_id'] ?? $fallbackProvider;
            $supplierProduct = \App\Domain\Products\Models\SupplierProduct::query()
                ->where('product_variant_id', $line['variant_id'])
                ->when($providerId, fn ($query) => $query->where('fulfillment_provider_id', $providerId))
                ->first();

            $unitPriceInUserCurrency = $this->convertItemPrice($line, $currencyConverter, $userCurrency, $order->id);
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
                    'name' => $line?->product['name'],
                    'variant' => $line->variant
                        ? $this->resolveVariantDisplayTitle($line->variant, $line->variant->title, $line?->product?->name)
                        : null,
                    'supplier_type' => $line->product?->supplier_type,
                ],
                'meta' => [
                    'media' => $line['media'] ?? null,
                    'coupon_code' => $coupon['code'] ?? null,
                    'supplier_type' => $line->product?->supplier_type,
                    'supplier_product_id' => $supplierProduct?->id,
                    'external_product_id' => $supplierProduct?->external_product_id,
                    'external_sku' => $supplierProduct?->external_sku,
                ],
            ]);
        }
    }

    private function convertItemPrice($line, CurrencyConversionService $currencyConverter, string $userCurrency, int $orderId): float
    {
        $lineCurrency = $this->resolveCheckoutCurrencyForItem($line);
        $unitPrice = $line->getSinglePrice();
        
        try {
            $unitPriceInUserCurrency = $currencyConverter->convertAmount($unitPrice, $lineCurrency, $userCurrency);
            if ($unitPriceInUserCurrency === null) {
                \Log::warning('Currency conversion returned null in mobile checkout', [
                    'source_price' => $unitPrice,
                    'source_currency' => $lineCurrency,
                    'target_currency' => $userCurrency,
                    'order_id' => $orderId,
                ]);
                return $unitPrice;
            }
            return $unitPriceInUserCurrency;
        } catch (\Throwable $e) {
            \Log::error('Currency conversion failed in mobile checkout', [
                'source_price' => $unitPrice,
                'source_currency' => $lineCurrency,
                'target_currency' => $userCurrency,
                'error' => $e->getMessage(),
                'order_id' => $orderId,
            ]);
            return $unitPrice;
        }
    }

    private function createOrderShippingLines(Order $order, array $shippingLines): void
    {
        foreach ($shippingLines as $shippingEntry) {
            OrderShipping::query()->create([
                'order_id' => $order->id,
                'fulfillment_provider_id' => $shippingEntry['fulfillment_provider_id'] ?? null,
                'name' => $shippingEntry['logistic_name'] ?? 'Shipping',
                'price' => $shippingEntry['logistic_price'] ?? 0,
                'logistic_name' => $shippingEntry['logistic_name'] ?? null,
                'logistic_price' => $shippingEntry['logistic_price'] ?? 0,
                'total_postage_fee' => $shippingEntry['total_postage_fee'] ?? ($shippingEntry['logistic_price'] ?? 0),
                'aging' => $shippingEntry['aging'] ?? null,
            ]);
        }
    }

    private function createPayment(Order $order, string $market, array $validated, ?array $coupon, bool $taxIncluded): Payment
    {
        return Payment::create([
            'order_id' => $order->id,
            // UAE pays by card through Stripe's hosted checkout; CI keeps Paystack.
            'provider' => $market === StorefrontMarket::UAE ? 'stripe' : 'paystack',
            'status' => 'pending',
            'provider_reference' => null,
            'amount' => $order->grand_total,
            'currency' => $order->currency,
            'paid_at' => null,
            'meta' => [
                'type' => 'checkout_pending',
                'payment_method' => $validated['payment_method'] ?? 'card',
                'coupon_code' => $coupon['code'] ?? null,
                'tax_included' => $taxIncluded,
            ],
        ]);
    }

    private function resolveCart(Request $request): Cart
    {
        $customer = $request->user();
        if (! $customer) {
            return (app(CartIdentityService::class)->resolveCart($request) ?? new Cart)
                ->loadMissing(['items.product.images', 'items.variant', 'shippings']);
        }

        $cart = Cart::query()
            ->where('user_id', $customer->id)
            ->orderByDesc('updated_at')
            ->first();

        if (! $cart) {
            $cart = Cart::query()->create([
                'user_id' => $customer->id,
            ]);
        }

        return $cart->loadMissing(['items.product.images', 'items.variant', 'shippings']);
    }

    private function refuseGuestOutsideUae(Request $request, ?string $market): void
    {
        if (! $request->user() && ! StorefrontMarket::guestCheckoutAllowed($market)) {
            abort(response()->json(['message' => 'You must log in first to continue shopping.'], 401));
        }
    }

    private function resolveCheckoutItems(Cart $cart, Request $request)
    {
        $selectedProductIds = collect($request->input('product_ids', []))
            ->filter(fn ($id) => is_numeric($id))
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values();

        if ($selectedProductIds->isEmpty()) {
            return $cart->items;
        }

        return $cart->items
            ->whereIn('product_id', $selectedProductIds->all())
            ->values();
    }

    private function validateAliExpressStockForCheckoutItems($cartItems, string $shipToCountry = 'CN'): ?string
    {
        $cartItems->loadMissing(['product', 'variant.product']);
        $service = app(AliExpressProductImportService::class);
        $shipToCountry = strtoupper(trim($shipToCountry)) !== '' ? strtoupper(trim($shipToCountry)) : 'CN';

        foreach ($cartItems as $item) {
            $product = $item->product;
            $variant = $item->variant;

            if (! $variant instanceof ProductVariant) {
                continue;
            }

            $supplierType = (string) ($product?->supplier_type ?? '');
            $metadata = is_array($variant->metadata ?? null) ? $variant->metadata : [];
            if ($supplierType !== 'aliexpress' && empty($metadata['ali_sku_id'])) {
                continue;
            }

            try {
                $liveStock = $service->refreshVariantLiveStock($variant, [
                    'ship_to_country' => $shipToCountry,
                ]);
            } catch (\Throwable $e) {
                report($e);

                continue;
            }

            if ($liveStock === null) {
                continue;
            }

            if ((int) $item->quantity > $liveStock) {
                $variantTitle = $this->resolveVariantDisplayTitle($variant, $variant->title, $product?->name);

                return $liveStock > 0
                    ? "AliExpress stock changed for {$product?->name} ({$variantTitle}). Only {$liveStock} left."
                    : "AliExpress stock changed for {$product?->name} ({$variantTitle}). This variant is now out of stock.";
            }

            if ((int) ($item->stock_on_hand ?? -1) !== $liveStock) {
                $item->forceFill(['stock_on_hand' => $liveStock])->save();
            }
        }

        return null;
    }

    /**
     * Build the authoritative checkout destination from validated mobile input.
     * Country defaults to the configured CI market so existing behavior is
     * unchanged when the app does not send a destination.
     *
     * @param  array<string, mixed>  $input
     * @return array{country:string,province?:string,city?:string,zip?:string}
     */
    private function resolveCheckoutDestination(array $input): array
    {
        $country = strtoupper(trim((string) ($input['country'] ?? '')));
        if ($country === '') {
            $country = strtoupper(trim(StorefrontMarket::defaultCountry()));
        }

        return array_filter([
            'country' => $country,
            'province' => $input['state'] ?? null,
            'city' => $input['city'] ?? null,
            'zip' => $input['postal_code'] ?? null,
        ], fn ($value) => $value !== null && $value !== '');
    }

    private function buildPricingPayload(Cart $cart, ?Customer $customer, $cartItems = null, ?array $destination = null): array
    {
        $cartItems = $cartItems ?? $cart->items;
        $destination ??= $this->resolveCheckoutDestination([]);

        // Create cache key based on cart state AND destination, so CI and UAE
        // pricing/shipping responses can never be served from each other.
        $cartItemsHash = md5(serialize($cartItems->map(fn ($item) => [
            'id' => $item->id,
            'product_id' => $item->product_id,
            'variant_id' => $item->variant_id,
            'quantity' => $item->quantity,
            'price' => $item->getSinglePrice(),
        ])->toArray()));
        $destinationHash = md5(json_encode($destination) ?: '');
        $cacheKey = "checkout:pricing:{$cart->id}:{$customer?->id}:{$cartItemsHash}:{$destinationHash}";

        return Cache::remember($cacheKey, now()->addMinutes(5), function () use ($cart, $customer, $cartItems, $destination) {
            $sourceCurrency = $this->resolveCheckoutCurrency($cartItems);
            $targetCurrency = app(UserPreferenceService::class)->getPreferences()['currency'] ?? 'XOF';
            $currencyConverter = app(CurrencyConversionService::class);

        $subtotal = (float) $cartItems->reduce(
            fn (float $carry, $item) => $carry + ((float) $item->quantity * (float) $item->getSinglePrice()),
            0.0
        );
        $coupon = $cart->applied_coupon_data ?? session('cart_coupon');
        $discounts = $this->calculateDiscounts($cartItems, $coupon, $customer, $subtotal, $cart);
        $discount = (float) ($discounts['amount'] ?? 0);
        $couponValidator = app(CouponValidator::class);
        $couponModel = $couponValidator->resolveFromSession($coupon);
        $shippingQuote = $cart->quoteShippingForItems($cartItems, false, $destination);
        $settings = app(\App\Services\Markets\MarketSettingsService::class)->checkoutSettings(app(\App\Services\Pricing\MarketPriceContext::class)->market());
        $shippingTotal = applyShippingRules((float) ($shippingQuote['total'] ?? 0), $subtotal, $discount, $settings, (bool) ($discounts['free_shipping'] ?? false));
        $taxTotal = $this->calculateTax(max(0, $subtotal - $discount), $settings);
        $taxIncluded = (bool) ($settings?->tax_included ?? false);
        $total = $subtotal + $shippingTotal - $discount + ($taxIncluded ? 0 : $taxTotal);
        $cartPayload = \App\Http\Resources\User\CartResource::collection($cartItems)->jsonSerialize();
        $promotionModels = app(PromotionEngine::class)->getApplicablePromotions([
            'lines' => $cartPayload,
            'subtotal' => $subtotal,
            'user_id' => $customer?->id,
        ]);
        $locale = app()->getLocale();
        $appliedPromotions = $promotionModels->map(function ($promo) use ($locale) {
            return [
                'id' => $promo->id,
                'name' => $promo->localizedValue('name', $locale) ?? $promo->name,
                'description' => $promo->localizedValue('description', $locale) ?? $promo->description,
                'type' => $promo->type,
                'value_type' => $promo->value_type,
                'value' => $promo->value,
                'start_at' => $promo->start_at,
                'end_at' => $promo->end_at,
                'targets' => $promo->targets,
                'conditions' => $promo->conditions,
            ];
        })->values()->all();
        $minimumRequirement = app(CartMinimumService::class)->evaluate(
            $subtotal,
            $discount,
            $shippingTotal,
            $promotionModels,
            $couponModel
        );
        $subtotal = $this->convertCheckoutAmount($currencyConverter, $subtotal, $sourceCurrency, $targetCurrency);
        $shippingTotal = $this->convertCheckoutAmount($currencyConverter, $shippingTotal, $sourceCurrency, $targetCurrency);
        $discount = $this->convertCheckoutAmount($currencyConverter, $discount, $sourceCurrency, $targetCurrency);
        $taxTotal = $this->convertCheckoutAmount($currencyConverter, $taxTotal, $sourceCurrency, $targetCurrency);
        $total = $this->convertCheckoutAmount($currencyConverter, $total, $sourceCurrency, $targetCurrency);
        $shippingLines = collect($shippingQuote['lines'] ?? [])->map(function (array $line) use ($currencyConverter, $sourceCurrency, $targetCurrency) {
            $line['logistic_price'] = $this->convertCheckoutAmount(
                $currencyConverter,
                (float) ($line['logistic_price'] ?? 0),
                $sourceCurrency,
                $targetCurrency
            );
            $line['total_postage_fee'] = $this->convertCheckoutAmount(
                $currencyConverter,
                (float) ($line['total_postage_fee'] ?? ($line['logistic_price'] ?? 0)),
                $sourceCurrency,
                $targetCurrency
            );

            return $line;
        })->values()->all();

        return [
            'subtotal' => $subtotal,
            'shipping' => $shippingTotal,
            'shipping_lines' => $shippingLines,
            'shipping_unavailable' => (bool) ($shippingQuote['unavailable'] ?? false),
            'shipping_unavailable_reason' => $shippingQuote['reason'] ?? null,
            'discount' => $discount,
            'tax' => $taxTotal,
            'total' => $total,
            'currency' => $targetCurrency,
            'applied_promotions' => $appliedPromotions,
            'minimum_cart_requirement' => $minimumRequirement,
            'coupon' => $discounts['coupon'] ?? null,
            'coupon_model' => $couponModel,
            'promotion_discounts' => $discounts['promotion_discounts'] ?? [],
            'discount_source' => $discounts['source'] ?? null,
            'label' => $discounts['label'] ?? null,
        ];
        });
    }

    private function calculateDiscounts($cartItems, ?array $coupon, ?Customer $customer, float $subtotal, ?Cart $cart = null): array
    {
        $couponValidator = app(CouponValidator::class);
        $couponModel = $couponValidator->resolveFromSession($coupon);
        
        if ($couponModel) {
            $error = $couponValidator->validateForCart($couponModel, $cartItems, $subtotal, $customer);
            if ($error) {
                $cart?->update(['applied_coupon_code' => null, 'applied_coupon_data' => null]);
                $couponModel = null;
            }
        }

        $couponDiscount = $couponModel ? $couponValidator->calculateDiscount($couponModel, $subtotal) : 0.0;
        $cartPayload = \App\Http\Resources\User\CartResource::collection($cartItems)->jsonSerialize();
        $campaign = app(CampaignManager::class)->bestForCart($cartPayload, $subtotal, $customer);

        if ($couponDiscount >= ($campaign['amount'] ?? 0)) {
            return $this->buildCouponDiscountResponse($couponModel, $couponDiscount);
        }

        return $this->buildCampaignDiscountResponse($campaign);
    }

    private function buildCouponDiscountResponse(?Coupon $couponModel, float $amount): array
    {
        return [
            'amount' => $amount,
            'label' => $couponModel ? __('Coupon: :code', ['code' => $couponModel->code]) : null,
            'source' => $couponModel ? 'coupon' : null,
            'coupon' => $couponModel ? $this->serializeCoupon($couponModel) : null,
            'coupon_model' => $couponModel,
            'promotion_discounts' => [],
        ];
    }

    private function buildCampaignDiscountResponse(array $campaign): array
    {
        return [
            'amount' => $campaign['amount'] ?? 0.0,
            'label' => $campaign['label'] ?? null,
            'source' => $campaign['source'] ?? null,
            'coupon' => null,
            'coupon_model' => null,
            'promotion_discounts' => $campaign['promotion_discounts'] ?? [],
        ];
    }

    private function resolveCheckoutCurrency($cartItems): string
    {
        return (string) (
            $cartItems->first()?->variant?->currency
            ?? $cartItems->first()?->product?->currency
            ?? config('currency.base', 'USD')
        );
    }

    private function resolveCheckoutCurrencyForItem($item): string
    {
        return (string) (
            $item?->variant?->currency
            ?? $item?->product?->currency
            ?? config('currency.base', 'USD')
        );
    }

    private function convertCheckoutAmount(
        CurrencyConversionService $currencyConverter,
        float $amount,
        string $sourceCurrency,
        string $targetCurrency
    ): float {
        return $currencyConverter->convertAmount($amount, $sourceCurrency, $targetCurrency) ?? $amount;
    }

    private function calculateTax(float $taxableAmount, ?SiteSetting $settings): float
    {
        if (! $settings || ! $settings->tax_rate) {
            return 0.0;
        }

        return round($taxableAmount * ((float) $settings->tax_rate / 100), 2);
    }

    private function serializeCoupon(Coupon $coupon): array
    {
        return [
            'id' => $coupon->id,
            'code' => $coupon->code,
            'type' => $coupon->type,
            'amount' => $coupon->amount,
            'min_order_total' => $coupon->min_order_total,
            'description' => $coupon->localizedValue('description', app()->getLocale()) ?? $coupon->description,
        ];
    }

    /**
     * @param array<int, array<string, mixed>> $promotionDiscounts
     */
    private function buildDiscountSnapshot(
        float $discountAmount,
        ?string $label,
        ?string $source,
        ?array $coupon,
        array $promotionDiscounts,
        string $currency
    ): array {
        return [
            'source' => $source,
            'label' => $label,
            'discount_total' => $discountAmount,
            'currency' => $currency,
            'coupon' => $coupon,
            'promotion_discounts' => array_values($promotionDiscounts),
            'computed_at' => now()->toIso8601String(),
        ];
    }

    private function recordPromotionUsage(Order $order, array $promotionDiscounts, float $subtotal, ?string $campaignSource): void
    {
        if (empty($promotionDiscounts)) {
            return;
        }

        $now = now();
        foreach ($promotionDiscounts as $discount) {
            if (empty($discount['promotion_id'])) {
                continue;
            }
            PromotionUsage::create([
                'promotion_id' => $discount['promotion_id'],
                'user_id' => null,
                'order_id' => $order->id,
                'discount_amount' => $discount['amount'] ?? null,
                'used_at' => $now,
                'meta' => [
                    'promotion_intent' => $discount['intent'] ?? null,
                    'pre_discount_subtotal' => $subtotal,
                    'discount_breakdown' => $promotionDiscounts,
                    'chosen_campaign_source' => $campaignSource,
                ],
            ]);
        }

        $intents = collect($promotionDiscounts)->pluck('intent')->filter()->unique()->values();
        $intentLabels = $intents->map(function ($intent) {
            return match ($intent) {
                'shipping_support' => 'Logistics support applied',
                'cart_growth' => 'Cart growth discount applied',
                'urgency' => 'Flash deal applied',
                'acquisition' => 'Acquisition offer applied',
                default => 'Promotion applied',
            };
        })->unique()->values()->all();

        OrderAuditLog::create([
            'order_id' => $order->id,
            'user_id' => null,
            'action' => 'promotion_applied',
            'note' => $intentLabels ? implode(' | ', $intentLabels) : 'Promotions applied during checkout',
            'payload' => [
                'discounts' => $promotionDiscounts,
                'pre_discount_subtotal' => $subtotal,
                'chosen_campaign_source' => $campaignSource,
            ],
        ]);
    }

    private function redeemCoupon(?Coupon $coupon, ?Customer $customer, Order $order, ?string $discountSource, float $discountAmount): void
    {
        if (! $coupon || $discountSource !== 'coupon' || $discountAmount <= 0) {
            return;
        }

        $coupon->increment('uses');

        if (! $customer) {
            return;
        }

        CouponRedemption::updateOrCreate(
            ['coupon_id' => $coupon->id, 'customer_id' => $customer->id],
            [
                'order_id' => $order->id,
                'status' => 'redeemed',
                'redeemed_at' => now(),
            ]
        );
    }

}

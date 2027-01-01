<?php

namespace App\Models;

use App\Http\Resources\User\CartResource;
use App\Infrastructure\Fulfillment\Clients\AliExpressClient;
use App\Infrastructure\Fulfillment\Clients\CJDropshippingClient;
use App\Services\Api\ApiException;
use App\Services\CartMinimumService;
use App\Services\Promotions\PromotionEngine;
use App\Services\Promotions\PromotionHomepageService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class Cart extends Model
{
    protected $fillable = [
        'user_id', 'session_id', 'visitor_id', 'product_id', 'fulfillment_provider_id',
        'variant_id', 'quantity', 'stock_on_hand', 'applied_coupon_code', 'applied_coupon_data'
    ];

    protected $casts = [
        'applied_coupon_data' => 'array',
    ];

    public function items()
    {
        return $this->hasMany(CartItem::class);
    }

    public function shippings()
    {
        return $this->hasMany(CartShipping::class);
    }

    public static function createCart(array $attributes = []): self
    {
        $defaults = auth('customer')->check()
            ? ['user_id' => auth('customer')->id()]
            : [
                'session_id' => session()->id(),
                'visitor_id' => request()->cookie(\App\Services\Analytics\VisitTrackingService::WEBSITE_COOKIE),
            ];

        return self::query()->create(array_merge($defaults, $attributes));
    }

    public function subTotal()
    {
        return $this->items->reduce(function ($carry, $item) {
            return $carry + $item->quantity * $item->getSinglePrice();
        }, 0);
    }

    public function discount(?array $coupon): float
    {
        if (!$coupon) {
            return 0.0;
        }

        $subtotal = $this->subTotal();
        if ($coupon['min_order_total'] && $subtotal < (float)$coupon['min_order_total']) {
            return 0.0;
        }

        if ($coupon['type'] === 'fixed') {
            return min((float)$coupon['amount'], $subtotal);
        }

        return round($subtotal * ((float)$coupon['amount'] / 100), 2);
    }

    public function calculateShippingFees(?array $destination = null, bool $useBrowsingMarket = true)
    {
        return $this->quoteShippingForItems($this->items, true, $destination, $useBrowsingMarket)['total'];
    }

    /**
     * @param  \Illuminate\Support\Collection<int, \App\Models\CartItem>  $items
     * @param  array{country?:string,province?:string,city?:string,zip?:string}|null $destination
     *         Optional checkout destination. When provided with a UAE country
     *         code, CJ freight is quoted CN -> AE via CJFreightService instead
     *         of the legacy CN -> default-warehouse quote. Omitting it keeps
     *         the existing CI behavior byte-for-byte for all current callers.
     * @return array{total: float, lines: array<int, array<string, mixed>>, unavailable: bool, reason: ?string}
     */
    public function quoteShippingForItems(Collection $items, bool $persist = false, ?array $destination = null, bool $useBrowsingMarket = true): array
    {
        $marketContext = app(\App\Services\Pricing\MarketPriceContext::class);

        if ($destination !== null && \App\Support\StorefrontMarket::marketForCountry($destination['country'] ?? null) === null) {
            return [
                'total' => 0.0,
                'lines' => [],
                'unavailable' => true,
                'reason' => 'Shipping country is not supported.',
            ];
        }

        if ($destination === null && $marketContext->market() === null) {
            return [
                'total' => 0.0,
                'lines' => [],
                'unavailable' => true,
                'reason' => 'Choose a shopping market to estimate shipping.',
            ];
        }

        // Market-aware pricing (Phase 1 — UAE). When no explicit destination is
        // passed by the caller, fall back to the session market selector so a
        // UAE-selected customers get CN -> AE freight. CI keeps the legacy
        // shipping path; unknown browsing markets are not treated as CI.
        if ($destination === null && $useBrowsingMarket) {
            $sessionCountry = session(\App\Support\StorefrontMarket::SESSION_KEY);
            if (\App\Support\StorefrontMarket::isUaeCountry(is_string($sessionCountry) ? $sessionCountry : null)) {
                $destination = ['country' => strtoupper(trim((string) $sessionCountry))];
            } elseif ($marketContext->isUae()) {
                $destination = ['country' => 'AE'];
            }
        }

        $providers = $items->groupBy('fulfillment_provider_id');
        $shippingLines = [];
        $shippingUnavailable = false;
        $shippingUnavailableReason = null;

        Log::info('Cart shipping calculation started', [
            'cart_id' => $this->id,
            'items' => $items->map(function ($item) {
                $price = $item->marketPriceResult();

                return [
                    'id' => $item->id,
                    'product_id' => $item->product_id,
                    'variant_id' => $item->variant_id,
                    'quantity' => $item->quantity,
                    'line_total' => $price['price'] !== null ? $item->quantity * $price['price'] : null,
                    'price_unavailable' => $price['price'] === null,
                ];
            })->toArray(),
            'providers' => $providers->keys()->toArray(),
        ]);

        if ($persist) {
            CartShipping::query()->where('cart_id', $this->id)->delete();
        }

        $default_warehouse = LocalWareHouse::query()->where('is_default', 1)->first();

        foreach ($providers as $provider_id => $providerItems) {
            $firstProviderItem = $providerItems->first();
            $providerSupplierType = (string) ($firstProviderItem?->product?->supplier_type ?? '');

            if ($provider_id == 1) {
                $result = \App\Support\StorefrontMarket::isUaeCountry($destination['country'] ?? null)
                    ? $this->cjUaeFreightQuote($providerItems, $destination, $persist)
                    : $this->cjShippingQuote($providerItems, $default_warehouse, $persist);
            } elseif ($providerSupplierType === 'aliexpress') {
                $result = $this->aliexpressShippingQuote($providerItems, $default_warehouse, $persist);
            } else {
                continue;
            }

            if ($result['line'] !== null) {
                $shippingLines[] = $result['line'];
            }
            if ($result['unavailable']) {
                $shippingUnavailable = true;
                $shippingUnavailableReason = $result['reason'];
            }
        }

        $weightResult = $this->calculateWeight($items);
        Log::info('Cart weight summary', [
            'cart_id' => $this->id,
            'total_weight_g' => $weightResult['total'],
            'weight_breakdown' => $weightResult['breakdown'],
        ]);

        return [
            'total' => (float) collect($shippingLines)->sum(fn ($line) => (float) ($line['logistic_price'] ?? 0)),
            'lines' => $shippingLines,
            'unavailable' => $shippingUnavailable,
            'reason' => $shippingUnavailableReason,
        ];
    }

    /**
     * UAE checkout freight: reuse the existing destination-aware CJ freight
     * service (CN -> AE). No CI warehouse rates, no $14/$15 per-kg fallbacks,
     * no invented rates — only what CJ itself quotes for the destination.
     */
    private function cjUaeFreightQuote(Collection $providerItems, ?array $destination, bool $persist): array
    {
        $productsForQuote = $providerItems->map(function ($item) {
            $variant = ProductVariant::query()->find($item['variant_id'] ?? null);
            $meta = is_array($variant?->metadata ?? null) ? $variant->metadata : [];
            $vid = $meta['cj_vid'] ?? null;

            if (! $vid) {
                return null;
            }

            return [
                'quantity' => (int) (@$item['quantity'] ?? 1),
                'vid' => (string) $vid,
            ];
        })->filter()->values()->all();

        if (empty($productsForQuote)) {
            Log::warning('Skipping CN->AE CJ freight quote because no valid cj_vid lines were found', [
                'cart_id' => $this->id,
                'provider_id' => 1,
            ]);
            return ['line' => null, 'unavailable' => true, 'reason' => 'No valid CJ variants found for shipping quote.'];
        }

        $country = strtoupper((string) ($destination['country'] ?? 'AE'));

        try {
            $options = app(\App\Domain\Fulfillment\Services\CJFreightService::class)->quote(
                array_filter([
                    'country' => $country,
                    'province' => $destination['province'] ?? $destination['state'] ?? null,
                    'city' => $destination['city'] ?? null,
                    'zip' => $destination['zip'] ?? $destination['postal_code'] ?? null,
                ], fn ($v) => $v !== null && $v !== ''),
                $productsForQuote
            );
        } catch (\Throwable $e) {
            Log::warning('CN->AE CJ freight calculation failed', [
                'cart_id' => $this->id,
                'error' => $e->getMessage(),
            ]);
            return ['line' => null, 'unavailable' => true, 'reason' => 'CJ shipping quote failed.'];
        }

        // Cheapest service that keeps the delivery window we promise; cheapest overall if none does.
        $lastNumber = fn ($text): int => (int) (preg_match('/(\d+)\D*$/', (string) $text, $match) ? $match[1] : 0);
        $promisedDays = $lastNumber(config('markets.markets.uae.delivery.delivery_window'));
        $options = collect($options)->sortBy('price');
        $company = $options->first(function (array $option) use ($lastNumber, $promisedDays): bool {
            $days = $lastNumber($option['estimatedDays']['max'] ?? $option['estimatedDays']['label'] ?? null);

            return $days > 0 && $days <= $promisedDays;
        }) ?? $options->first();

        if (! $company) {
            return ['line' => null, 'unavailable' => true, 'reason' => 'CJ returned no shipping options for one or more cart items.'];
        }

        $line = [
            'cart_id' => $this['id'],
            'fulfillment_provider_id' => 1,
            'logistic_name' => $company['logisticName'] ?? null,
            'logistic_price' => (float) ($company['price'] ?? 0),
            'total_postage_fee' => (float) ($company['price'] ?? 0),
            'aging' => isset($company['estimatedDays']) ? json_encode($company['estimatedDays']) : null,
        ];

        if ($persist) {
            CartShipping::query()->create($line);
        }

        return ['line' => $line, 'unavailable' => false, 'reason' => null];
    }

    private function cjShippingQuote(Collection $providerItems, $defaultWarehouse, bool $persist): array
    {
        $productsForQuote = $providerItems->map(function ($item) {
            $vid = null;
            if (isset($item['variant_id'])) {
                $variant = ProductVariant::query()->find($item['variant_id']);
                $meta = is_array($variant?->metadata ?? null) ? $variant->metadata : [];
                $vid = $meta['cj_vid'] ?? null;
            }

            if (! $vid) {
                return null;
            }

            return [
                'quantity' => (int) (@$item['quantity'] ?? 1),
                'vid' => (string) $vid,
            ];
        })->filter()->values()->all();

        if (empty($productsForQuote)) {
            Log::warning('Skipping CJ freight quote because no valid cj_vid lines were found', [
                'cart_id' => $this->id,
                'provider_id' => 1,
            ]);
            return ['line' => null, 'unavailable' => true, 'reason' => 'No valid CJ variants found for shipping quote.'];
        }

        $client = app(CJDropshippingClient::class);

        $payload = [
            'startCountryCode' => 'CN',
            'endCountryCode' => @$defaultWarehouse->country ?? 'CN',
            'products' => $productsForQuote,
        ];

        try {
            $result = $client->freightCalculate($payload);

            if (isset($result->data)) {
                $data = collect($result->data);
                $company = $data->sortBy('logisticPrice')->first();

                if (isset($company)) {
                    $line = [
                        'cart_id' => $this['id'],
                        'fulfillment_provider_id' => 1,
                        'logistic_name' => @$company['logisticName'],
                        'logistic_price' => @$company['logisticPrice'],
                        'total_postage_fee' => @$company['totalPostageFee'],
                        'aging' => @$company['logisticAging'],
                    ];
                    if ($persist) {
                        CartShipping::query()->create($line);
                    }
                    return ['line' => $line, 'unavailable' => false, 'reason' => null];
                }
            }

            return ['line' => null, 'unavailable' => true, 'reason' => 'CJ returned no shipping options for one or more cart items.'];
        } catch (ApiException $e) {
            $message = strtolower($e->getMessage());
            Log::warning('CJ freight calculation failed', [
                'cart_id' => $this->id,
                'provider_id' => 1,
                'error' => $e->getMessage(),
            ]);
            return ['line' => null, 'unavailable' => true, 'reason' => 'CJ shipping quote failed.'];
        } catch (\Throwable $e) {
            Log::warning('Unexpected CJ freight calculation failure', [
                'cart_id' => $this->id,
                'provider_id' => 1,
                'error' => $e->getMessage(),
            ]);
            return ['line' => null, 'unavailable' => true, 'reason' => 'CJ shipping quote failed.'];
        }
    }

    private function aliexpressShippingQuote(Collection $providerItems, $defaultWarehouse, bool $persist): array
    {
        $client = app(AliExpressClient::class);
        $providerTotal = 0.0;
        $providerMaxDays = null;
        $providerMethods = [];

        foreach ($providerItems as $item) {
            $variant = $item->variant ?? ProductVariant::query()->with('product.localWarehouse')->find($item['variant_id']);
            $product = $item->product ?? $variant?->product;
            $supplierProduct = \App\Domain\Products\Models\SupplierProduct::query()
                ->where('product_variant_id', $item['variant_id'])
                ->where('fulfillment_provider_id', 1)
                ->first();

            $warehouse = $product?->localWarehouse ?? $defaultWarehouse;
            $shipToCountry = strtoupper((string) ($warehouse?->country ?? 'CN'));
            $variantMetadata = is_array($variant?->metadata ?? null) ? $variant->metadata : [];
            $productAttributes = is_array($product?->attributes ?? null) ? $product->attributes : [];
            $productId = $supplierProduct?->external_product_id ?? ($productAttributes['ali_item_id'] ?? null);
            $selectedSkuId = $supplierProduct?->external_sku ?? ($variantMetadata['ali_sku_id'] ?? null);

            if (! $productId || ! $selectedSkuId) {
                Log::warning('Skipping AliExpress freight quote because product mapping is incomplete', [
                    'cart_id' => $this->id,
                    'item_id' => $item->id,
                    'product_id' => $item->product_id,
                    'variant_id' => $item->variant_id,
                ]);
                return ['line' => null, 'unavailable' => true, 'reason' => 'AliExpress shipping quote failed because product mapping is incomplete.'];
            }

            try {
                $result = $client->freightQuery([
                    'quantity' => (int) ($item['quantity'] ?? 1),
                    'shipToCountry' => $shipToCountry !== '' ? $shipToCountry : 'CN',
                    'productId' => (string) $productId,
                    'language' => 'en',
                    'locale' => 'en_US',
                    'selectedSkuId' => (string) $selectedSkuId,
                    'currency' => (string) ($variant?->currency ?? $product?->currency ?? 'USD'),
                ]);

                $options = collect(data_get($result, 'result.delivery_options', []))
                    ->filter(fn ($option) => is_array($option))
                    ->map(function (array $option) {
                        $feeCent = $option['shipping_fee_cent'] ?? null;
                        $fee = is_numeric($feeCent)
                            ? ((float) $feeCent / 100)
                            : ((isset($option['free_shipping']) && $option['free_shipping']) ? 0.0 : null);

                        return [
                            'name' => $option['company'] ?? $option['code'] ?? 'AliExpress',
                            'code' => $option['code'] ?? null,
                            'price' => $fee,
                            'max_days' => isset($option['max_delivery_days']) && is_numeric($option['max_delivery_days'])
                                ? (int) $option['max_delivery_days']
                                : null,
                            'raw' => $option,
                        ];
                    })
                    ->filter(fn ($option) => $option['price'] !== null)
                    ->sortBy('price')
                    ->values();

                $best = $options->first();
                if (! $best) {
                    return ['line' => null, 'unavailable' => true, 'reason' => 'AliExpress returned no delivery options for one or more cart items.'];
                }

                $providerTotal += (float) $best['price'];
                $providerMethods[] = $best['name'];
                $providerMaxDays = $providerMaxDays === null
                    ? $best['max_days']
                    : max((int) $providerMaxDays, (int) ($best['max_days'] ?? 0));
            } catch (\Throwable $e) {
                Log::warning('AliExpress freight calculation failed', [
                    'cart_id' => $this->id,
                    'item_id' => $item->id,
                    'error' => $e->getMessage(),
                ]);
                return ['line' => null, 'unavailable' => true, 'reason' => 'AliExpress shipping quote failed.'];
            }
        }

        $line = [
            'cart_id' => $this['id'],
            'fulfillment_provider_id' => 1,
            'logistic_name' => implode(' + ', array_values(array_unique(array_filter($providerMethods)))),
            'logistic_price' => round($providerTotal, 2),
            'total_postage_fee' => round($providerTotal, 2),
            'aging' => $providerMaxDays,
        ];
        if ($persist) {
            CartShipping::query()->create($line);
        }
        return ['line' => $line, 'unavailable' => false, 'reason' => null];
    }

    private function calculateWeight(Collection $items): array
    {
        $total = 0;
        $breakdown = [];

        foreach ($items as $item) {
            $variant = $item->variant;
            $product = $item->product;
            $product_attrs = $product?->getOriginal('attributes');
            if (is_string($product_attrs)) {
                $product_attrs = json_decode($product_attrs, true);
            }
            if (!is_array($product_attrs)) {
                $product_attrs = [];
            }
            $meta = $variant?->metadata ?? [];
            if (is_string($meta)) {
                $meta = json_decode($meta, true);
            }
            if (!is_array($meta)) {
                $meta = [];
            }
            $unit_weight = 0;

            if (isset($variant)) {
                if (isset($product_attrs['cj_payload']['packingWeight'])) {
                    $pack_weight = $product_attrs['cj_payload']['packingWeight'];
                    $pack_weight = explode('-', (string) $pack_weight);
                    $unit_weight = $pack_weight[count($pack_weight) - 1] ?? 0;
                    $breakdown[] = ['item_id' => $item->id, 'source' => 'packingWeight_variant_path', 'weight' => $unit_weight, 'unit' => 'g'];
                } else if (isset($product_attrs['cj_payload']['productWeight'])) {
                    $weight = $product_attrs['cj_payload']['productWeight'];
                    $weight = explode('-', (string) $weight);
                    $unit_weight = $weight[count($weight) - 1] ?? 0;
                    $breakdown[] = ['item_id' => $item->id, 'source' => 'productWeight', 'weight' => $unit_weight, 'unit' => 'g'];
                } else if (isset($meta['cj_variant']['variantWeight'])) {
                    $unit_weight = $meta['cj_variant']['variantWeight'];
                    $breakdown[] = ['item_id' => $item->id, 'source' => 'variantWeight', 'weight' => $unit_weight, 'unit' => 'g'];
                }
            } else {
                if (isset($product_attrs['cj_payload']['packingWeight'])) {
                    $pack_weight = $product_attrs['cj_payload']['packingWeight'];
                    $pack_weight = explode('-', (string) $pack_weight);
                    $unit_weight = $pack_weight[count($pack_weight) - 1] ?? 0;
                    $breakdown[] = ['item_id' => $item->id, 'source' => 'packingWeight', 'weight' => $unit_weight, 'unit' => 'g'];
                } else if (isset($product_attrs['cj_payload']['productWeight'])) {
                    $weight = $product_attrs['cj_payload']['productWeight'];
                    $weight = explode('-', (string) $weight);
                    $unit_weight = $weight[count($weight) - 1] ?? 0;
                    $breakdown[] = ['item_id' => $item->id, 'source' => 'productWeight', 'weight' => $unit_weight, 'unit' => 'g'];
                }
            }

            $total += (float) $unit_weight * $item->quantity;
        }

        return ['total' => $total, 'breakdown' => $breakdown];
    }

    public function emptyCart()
    {
        $this->items()->delete();
        $this->shippings()->delete();
        $this->delete();
    }

    public static function GetCustomerOrGuestCart()
    {
        return app(\App\Services\Cart\CartIdentityService::class)->resolveCart(request(), auth('customer')->user());
    }

    public static function GetGuestCart()
    {
        return app(\App\Services\Cart\CartIdentityService::class)->resolveCart(request(), null);
    }

    public static function mergeCartAfterLogin($session_id)
    {
        $customer = auth('customer')->user();
        if (! $customer) {
            return null;
        }

        return app(\App\Services\Cart\CartIdentityService::class)
            ->mergeGuestCartIntoCustomer(request(), $customer, $session_id);
    }

    public function getSummery(?array $destination = null, bool $useBrowsingMarket = true)
    {
        $cart_items = $this->items;
        $marketContext = app(\App\Services\Pricing\MarketPriceContext::class);
        $unavailableLine = $cart_items->first(
            fn (CartItem $item): bool => $item->marketPriceResult()['price'] === null
        );

        if ($unavailableLine !== null) {
            $market = $marketContext->market();
            $settings = app(\App\Services\Markets\MarketSettingsService::class)->checkoutSettings(app(\App\Services\Pricing\MarketPriceContext::class)->market());

            return $this->unavailableSummary(
                $market,
                $settings,
                true,
                $unavailableLine->marketPriceResult()['reason'],
                false,
                null,
            );
        }

        $customer = auth('customer')->user();

        $subtotal = $this->subTotal();
        $shippingQuote = $this->quoteShippingForItems($cart_items, true, $destination, $useBrowsingMarket);
        if ($shippingQuote['unavailable']) {
            return $this->unavailableSummary(
                $marketContext->market(),
                app(\App\Services\Markets\MarketSettingsService::class)->checkoutSettings(app(\App\Services\Pricing\MarketPriceContext::class)->market()),
                false,
                null,
                true,
                $shippingQuote['reason'],
            );
        }
        $shipping = (float) $shippingQuote['total'];

        $coupon = $this->applied_coupon_data ?? session('cart_coupon');
        $discounts = calculateDiscounts($this, $cart_items, $coupon, $customer, $subtotal);
        $discount = @$discounts['amount']??0;
        $promotionDiscounts = @$discounts['promotion_discounts'] ?? [];

        $settings = app(\App\Services\Markets\MarketSettingsService::class)->checkoutSettings(app(\App\Services\Pricing\MarketPriceContext::class)->market());

        $shippingTotal = applyShippingRules($shipping, $subtotal, $discount, $settings, (bool) ($discounts['free_shipping'] ?? false));
        $taxTotal = calculateTaxFromSettings(max(0, $subtotal - $discount), $settings);
        $taxIncluded = (bool)($settings?->tax_included ?? false);
        $total = $subtotal + $shippingTotal - $discount + ($taxIncluded ? 0 : $taxTotal);
        $firstItem = $cart_items->first();
        $currency = $firstItem?->variant?->currency ?? $firstItem?->product?->currency ?? 'USD';

        Log::info('Cart::getSummery calculation', [
            'subtotal' => $subtotal,
            'shipping_total' => $shippingTotal,
            'discount' => $discount,
            'tax_total' => $taxTotal,
            'tax_included' => $taxIncluded,
            'final_total' => $total,
            'currency' => $currency,
            'cart_items_count' => $cart_items->count(),
        ]);

        return $this->buildSummaryResponse(
            $subtotal, $shippingTotal, $discount, $discounts,
            $promotionDiscounts, $coupon, $taxTotal, $taxIncluded,
            $total, $currency, $cart_items, $settings
        );
    }

    private function buildSummaryResponse(
        float $subtotal, float $shippingTotal, float $discount, array $discounts,
        array $promotionDiscounts, $coupon, float $taxTotal, bool $taxIncluded,
        float $total, string $currency, Collection $cart_items, $settings
    ): array {
        $cartContext = $this->buildCartContext($cart_items, $subtotal);
        $promotionModels = app(PromotionEngine::class)->getApplicablePromotions($cartContext);
        $appliedPromotions = $this->mapPromotions($promotionModels);

        $productIds = $cart_items->pluck('product_id')->filter()->unique()->values()->all();
        $categoryIds = $cart_items->map(fn($line) => $line->product?->category_id)->filter()->unique()->values()->all();
        $cartPromotions = app(PromotionHomepageService::class)->getPromotionsForPlacement('checkout', $productIds, $categoryIds);
        $minimumRequirement = app(CartMinimumService::class)->evaluate(
            $subtotal, $discount, $shippingTotal, $promotionModels,
            app(\App\Services\Coupons\CouponValidator::class)->resolveFromSession($coupon),
        );

        return [
            'subtotal' => $subtotal,
            'shipping' => $shippingTotal,
            'shippingTotal' => $shippingTotal,
            'discount' => $discount,
            'coupon' => $coupon,
            'discount_label' => @$discounts['label'],
            'discount_source' => @$discounts['source'],
            'promotionDiscounts' => $promotionDiscounts,
            'appliedPromotions' => $appliedPromotions,
            'cartPromotions' => $cartPromotions,
            'minimum_cart_requirement' => $minimumRequirement,
            'tax_total' => $taxTotal,
            'tax_label' => $settings?->tax_label ?? 'Tax',
            'tax_included' => $taxIncluded,
            'total' => $total,
            'currency' => $currency,
            'price_unavailable' => false,
            'price_unavailable_reason' => null,
            'shipping_unavailable' => false,
            'shipping_unavailable_reason' => null,
            'shipping_method' => 'standard',
            'raw' => [
                'subtotal' => $subtotal,
                'shipping' => $shippingTotal,
                'discount' => $discount,
                'tax_total' => $taxTotal,
                'total' => $total,
                'currency' => $currency,
            ],
        ];
    }

    private function unavailableSummary(
        ?string $market,
        ?SiteSetting $settings,
        bool $priceUnavailable,
        ?string $priceReason,
        bool $shippingUnavailable,
        ?string $shippingReason,
    ): array {
        return [
            'subtotal' => null,
            'shipping' => null,
            'shippingTotal' => null,
            'discount' => null,
            'coupon' => null,
            'discount_label' => null,
            'discount_source' => null,
            'promotionDiscounts' => [],
            'appliedPromotions' => [],
            'cartPromotions' => [],
            'minimum_cart_requirement' => null,
            'tax_total' => null,
            'tax_label' => $settings?->tax_label ?? 'Tax',
            'tax_included' => (bool) ($settings?->tax_included ?? false),
            'total' => null,
            'currency' => $market !== null
                ? app(\App\Services\Currency\MarketMoneyService::class)->currencyForMarket($market)
                : null,
            'price_unavailable' => $priceUnavailable,
            'price_unavailable_reason' => $priceReason,
            'shipping_unavailable' => $shippingUnavailable,
            'shipping_unavailable_reason' => $shippingReason,
            'shipping_method' => 'standard',
            'raw' => null,
        ];
    }

    private function mapPromotions($promotionModels): array
    {
        $locale = app()->getLocale();

        return $promotionModels->map(function ($promo) use ($locale) {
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
    }

    protected function buildCartContext(Collection $cartItems, float $subtotal): array
    {
        return [
            'lines' => (CartResource::collection($cartItems))->jsonSerialize(),
            'subtotal' => $subtotal,
            'user_id' => auth('customer')->id(),
        ];
    }

}

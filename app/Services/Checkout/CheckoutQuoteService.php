<?php

declare(strict_types=1);

namespace App\Services\Checkout;

use App\Domain\Products\Models\SupplierProduct;
use App\Exceptions\CartItemPriceUnavailable;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Customer;
use App\Models\SiteSetting;
use App\Services\Currency\CurrencyConversionService;
use App\Services\Currency\MarketMoneyService;
use App\Services\Pricing\MarketPriceContext;
use App\Support\StorefrontMarket;
use Illuminate\Support\Collection;

final class CheckoutQuoteService
{
    public function __construct(
        private readonly MarketMoneyService $money,
        private readonly CurrencyConversionService $converter,
        private readonly MarketPriceContext $marketContext,
    ) {}

    /**
     * Build the authoritative checkout quote for a cart and shipping destination.
     *
     * All calculations start from canonical USD pricing. The result is converted
     * once into the destination market currency and carries the FX snapshot used.
     *
     * @param  array{country?:string,province?:string,state?:string,city?:string,zip?:string,postal_code?:string}  $destination
     */
    public function quote(Cart $cart, array $destination, ?Customer $customer = null, ?Collection $items = null): CheckoutQuote
    {
        try {
            return $this->buildQuote($cart, $destination, $customer, $items);
        } catch (CheckoutQuoteException|\PDOException $e) {
            throw $e;
        } catch (\InvalidArgumentException|\RuntimeException $e) {
            throw new CheckoutQuoteException($e->getMessage(), 0, $e);
        }
    }

    /**
     * @param  array{country?:string,province?:string,state?:string,city?:string,zip?:string,postal_code?:string}  $destination
     */
    private function buildQuote(Cart $cart, array $destination, ?Customer $customer, ?Collection $selectedItems): CheckoutQuote
    {
        $country = strtoupper(trim((string) ($destination['country'] ?? '')));

        try {
            $market = StorefrontMarket::marketForCountryOrFail($country);
        } catch (\InvalidArgumentException $e) {
            throw new CheckoutQuoteException($e->getMessage(), 0, $e);
        }

        if (! StorefrontMarket::isMarketEnabled($market)) {
            throw new CheckoutQuoteException('The requested shopping market is not currently available.');
        }

        $country = match ($market) {
            StorefrontMarket::UAE => 'AE',
            StorefrontMarket::CI => 'CI',
            default => $country,
        };

        $this->marketContext->setCountry($country);

        $cart->loadMissing(['items.product', 'items.variant']);

        $items = $selectedItems ?? $cart->items;

        if ($items->isEmpty()) {
            throw new CheckoutQuoteException('Your cart is empty.');
        }
        $items->loadMissing(['product', 'variant']);

        foreach ($items as $item) {
            $price = $item->marketPriceResult();
            if ($price['price'] === null) {
                throw new CheckoutQuoteException(
                    $price['reason'] === 'product_unavailable_in_market'
                        ? __("Some items aren't available in this country. Remove them to continue.")
                        : 'Pricing is unavailable for one or more cart items ('.$price['reason'].').',
                    0,
                    new CartItemPriceUnavailable((string) $price['reason'])
                );
            }
        }

        $shippingDestination = $this->normalizeDestination($destination, $country);

        $shippingQuote = $cart->quoteShippingForItems($items, false, $shippingDestination);

        $cart->load(['items.product', 'items.variant']);
        $items->loadMissing(['product', 'variant']);

        if ($items->isEmpty()) {
            throw new CheckoutQuoteException('Your cart is empty.');
        }

        if ($shippingQuote['unavailable'] ?? false) {
            throw new CheckoutQuoteException(
                (string) ($shippingQuote['reason'] ?? 'Shipping is unavailable for this destination.')
            );
        }

        if ($market === StorefrontMarket::UAE && empty($shippingQuote['lines'])) {
            throw new CheckoutQuoteException('Shipping is unavailable for this destination.');
        }

        $subtotalBase = $this->baseSubtotal($items);
        $shippingBase = (float) ($shippingQuote['total'] ?? 0);

        $coupon = $cart->applied_coupon_data ?? session('cart_coupon');
        $discounts = calculateDiscounts($cart, $items, $coupon, $customer, $subtotalBase);

        $discountBase = (float) ($discounts['amount'] ?? 0);
        $promotionDiscounts = (array) ($discounts['promotion_discounts'] ?? []);
        $couponModel = $discounts['coupon_model'] ?? null;
        $couponSnapshot = is_array($discounts['coupon'] ?? null)
            ? $discounts['coupon']
            : ($couponModel?->serializeCoupon());

        $settings = app(\App\Services\Markets\MarketSettingsService::class)->checkoutSettings($market);
        $shippingBase = applyShippingRules(
            $shippingBase,
            $subtotalBase,
            $discountBase,
            $settings,
            (bool) ($discounts['free_shipping'] ?? false)
        );

        $taxBase = calculateTaxFromSettings(max(0, $subtotalBase - $discountBase), $settings);
        $taxIncluded = (bool) ($settings?->tax_included ?? false);
        $grandBase = $subtotalBase + $shippingBase - $discountBase + ($taxIncluded ? 0 : $taxBase);

        $currency = $this->money->currencyForMarket($market);
        $fxSnapshot = $this->money->fxSnapshotForMarket($market);
        $decimals = (int) config("currency.decimals.{$currency}", 2);

        $subtotal = $this->money->convertFromUsd($subtotalBase, $market);
        $shippingTotal = $this->money->convertFromUsd($shippingBase, $market);
        $discountTotal = $this->money->convertFromUsd($discountBase, $market);
        $taxTotal = $this->money->convertFromUsd($taxBase, $market);
        $grandTotal = $this->money->convertFromUsd($grandBase, $market);

        $lines = $items
            ->map(fn (CartItem $item): CheckoutQuoteLine => $this->buildLine($item, $market, $currency, $decimals))
            ->values()
            ->all();

        $shippingLines = array_map(function (array $line) use ($market, $decimals): array {
            return [
                'name' => $line['logistic_name'] ?? null,
                'price' => $this->round($this->money->convertFromUsd((float) ($line['logistic_price'] ?? 0), $market), $decimals),
                'total_postage_fee' => $this->round($this->money->convertFromUsd((float) ($line['total_postage_fee'] ?? 0), $market), $decimals),
                'aging' => $line['aging'] ?? null,
                'fulfillment_provider_id' => $line['fulfillment_provider_id'] ?? null,
            ];
        }, array_values((array) ($shippingQuote['lines'] ?? [])));

        $promotionDiscounts = $this->convertPromotionDiscounts($promotionDiscounts, $market);

        $discountSnapshot = buildDiscountSnapshot(
            $discountTotal,
            $discounts['label'] ?? null,
            $discounts['source'] ?? null,
            is_array($couponSnapshot) ? $couponSnapshot : null,
            $promotionDiscounts,
            $currency
        );

        $couponCode = is_array($coupon)
            ? ($coupon['code'] ?? null)
            : ($couponModel?->code ?? null);

        return new CheckoutQuote(
            market: $market,
            country: $country,
            baseCurrency: MarketMoneyService::BASE_CURRENCY,
            baseTotal: $this->round($grandBase, 2),
            currency: $currency,
            subtotal: $subtotal,
            shippingTotal: $shippingTotal,
            discountTotal: $discountTotal,
            taxTotal: $taxTotal,
            grandTotal: $grandTotal,
            fxSnapshot: $fxSnapshot,
            lines: $lines,
            shippingLines: $shippingLines,
            discountSnapshot: $discountSnapshot,
            discountSource: $discounts['source'] ?? null,
            couponCode: $couponCode,
            promotionDiscounts: $promotionDiscounts,
        );
    }

    /**
     * @param  Collection<int, CartItem>  $items
     */
    private function baseSubtotal(Collection $items): float
    {
        return (float) $items->sum(function (CartItem $item): float {
            $sourceCurrency = (string) ($item->variant?->currency ?? $item->product?->currency ?? 'USD');

            return (int) $item->quantity * $this->toBaseUsd($item->getSinglePrice(), $sourceCurrency);
        });
    }

    private function buildLine(CartItem $item, string $market, string $currency, int $decimals): CheckoutQuoteLine
    {
        $sourceCurrency = (string) ($item->variant?->currency ?? $item->product?->currency ?? 'USD');
        $unitPriceBase = $this->toBaseUsd($item->getSinglePrice(), $sourceCurrency);
        $unitPrice = $this->money->convertFromUsd($unitPriceBase, $market);
        $total = $this->round($unitPrice * (int) $item->quantity, $decimals);
        $totalBase = $this->round($unitPriceBase * (int) $item->quantity, 2);

        $providerId = $item->fulfillment_provider_id !== null ? (int) $item->fulfillment_provider_id : null;
        $supplierProduct = null;

        if ($item->variant_id !== null) {
            $supplierProduct = SupplierProduct::query()
                ->where('product_variant_id', $item->variant_id)
                ->when($providerId, fn ($query) => $query->where('fulfillment_provider_id', $providerId))
                ->first();
        }

        $product = $item->product;
        $variant = $item->variant;
        $media = $product?->images?->sortBy('position')->pluck('url')->values()->all() ?? [];

        return new CheckoutQuoteLine(
            cartItemId: (int) $item->id,
            productId: (int) $item->product_id,
            variantId: $item->variant_id !== null ? (int) $item->variant_id : null,
            fulfillmentProviderId: $providerId,
            quantity: (int) $item->quantity,
            unitPrice: $unitPrice,
            total: $total,
            unitPriceBase: $unitPriceBase,
            totalBase: $totalBase,
            currency: $currency,
            supplierProductId: $supplierProduct?->id,
            sourceSku: $supplierProduct?->external_sku ?? $variant?->sku,
            snapshot: [
                'name' => $product?->name,
                'variant' => $variant?->title,
                'supplier_type' => $product?->supplier_type,
            ],
            meta: [
                'media' => $media,
                'supplier_type' => $product?->supplier_type,
                'supplier_product_id' => $supplierProduct?->id,
                'external_product_id' => $supplierProduct?->external_product_id,
                'external_sku' => $supplierProduct?->external_sku,
            ],
        );
    }

    /**
     * @param  array<string, mixed>  $destination
     * @return array{country:string,province?:string,city?:string,zip?:string}
     */
    private function normalizeDestination(array $destination, string $country): array
    {
        $province = $destination['province'] ?? $destination['state'] ?? null;
        $zip = $destination['zip'] ?? $destination['postal_code'] ?? null;

        return array_filter([
            'country' => $country,
            'province' => $province !== null && $province !== '' ? (string) $province : null,
            'city' => isset($destination['city']) && $destination['city'] !== '' ? (string) $destination['city'] : null,
            'zip' => $zip !== null && $zip !== '' ? (string) $zip : null,
        ], static fn (mixed $value): bool => $value !== null);
    }

    /**
     * @param  array<int, array<string, mixed>>  $discounts
     * @return array<int, array<string, mixed>>
     */
    private function convertPromotionDiscounts(array $discounts, string $market): array
    {
        return array_map(function (array $discount) use ($market): array {
            if (isset($discount['amount']) && is_numeric($discount['amount'])) {
                $discount['amount'] = $this->money->convertFromUsd((float) $discount['amount'], $market);
            }

            if (($discount['value_type'] ?? null) === 'fixed' && isset($discount['value']) && is_numeric($discount['value'])) {
                $discount['value'] = $this->money->convertFromUsd((float) $discount['value'], $market);
            }

            return $discount;
        }, $discounts);
    }

    private function toBaseUsd(float $amount, string $sourceCurrency): float
    {
        $sourceCurrency = strtoupper(trim($sourceCurrency)) ?: MarketMoneyService::BASE_CURRENCY;

        if ($sourceCurrency === MarketMoneyService::BASE_CURRENCY) {
            return $amount;
        }

        $converted = $this->converter->convertAmount($amount, $sourceCurrency, MarketMoneyService::BASE_CURRENCY);

        if ($converted === null) {
            throw new CheckoutQuoteException("Unable to convert {$sourceCurrency} pricing to USD.");
        }

        return (float) $converted;
    }

    private function round(float $amount, int $decimals): float
    {
        return round($amount, $decimals);
    }
}

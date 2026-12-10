<?php

namespace App\Models;

use App\Exceptions\CartItemPriceUnavailable;
use App\Domain\Products\Models\ProductVariant;
use App\Domain\Products\Services\PricingService;
use Illuminate\Database\Eloquent\Model;

class CartItem extends Model
{
    protected $fillable = [
        'cart_id', 'product_id', 'fulfillment_provider_id', 'variant_id', 'quantity', 'stock_on_hand'
    ];

    protected $with = ['product', 'variant'];

    public function product()
    {
        // Unscoped so a line hidden in this market still shows its name; the
        // explicit isAvailableInMarket() check blocks pricing and checkout.
        return $this->belongsTo(Product::class)->withoutGlobalScope(Product::MARKET_SCOPE);
    }

    public function variant()
    {
        return $this->belongsTo(ProductVariant::class);
    }


    public function getSinglePrice(): float
    {
        // Market-aware pricing (Phase 1 — UAE). For the CI market this returns
        // exactly the same value as before (stored variant/product price path).
        // For the UAE market it computes a price WITHOUT the CI external
        // shipping component and NEVER silently falls back to the CI price.
        $marketContext = app(\App\Services\Pricing\MarketPriceContext::class);
        $market = $marketContext->market();
        if ($market === null) {
            throw new CartItemPriceUnavailable('A shopping market must be selected before pricing this cart item.');
        }
        if (! $this->isAvailableInMarket($market)) {
            throw new CartItemPriceUnavailable('This product is not available in the selected market.');
        }
        if ($marketContext->isUae()) {
            if ($this->product === null) {
                throw new CartItemPriceUnavailable('The product for this cart item is unavailable.');
            }

            try {
                return $this->variant !== null
                    ? $marketContext->priceForVariant($this->variant, $this->product)
                    : $marketContext->priceForProduct($this->product);
            } catch (\Throwable $exception) {
                throw new CartItemPriceUnavailable(
                    'The UAE price for this cart item is unavailable: '.$exception->getMessage(),
                    $exception
                );
            }
        }

        // Try variant price first
        $price = (float)($this?->variant?->price ?? 0);
        
        // If no variant price, try product selling price
        if ($price <= 0) {
            $price = (float)($this?->product?->selling_price ?? 0);
        }
        
        // If still no price, try to calculate from cost price with minimum margin
        if ($price <= 0) {
            $costPrice = (float)($this?->variant?->cost_price ?? $this?->product?->cost_price ?? 0);
            if ($costPrice > 0) {
                $pricingService = app(PricingService::class);
                $price = $this?->variant
                    ? $pricingService->minimumPriceForVariant($this->variant, $this->product, $costPrice)
                    : ($this?->product
                        ? $pricingService->minimumPriceForProduct($this->product, $costPrice)
                        : $pricingService->minSellingPrice($costPrice, 'USD'));
            }
        }
        
        // Never substitute a made-up amount when stored and cost-based prices
        // are absent. Callers that build totals must fail closed.
        if ($price <= 0) {
            \Log::warning('Cart item price is unavailable', [
                'cart_item_id' => $this->id,
                'product_id' => $this->product_id,
                'variant_id' => $this->variant_id,
                'variant_price' => $this?->variant?->price,
                'product_selling_price' => $this?->product?->selling_price,
                'variant_cost_price' => $this?->variant?->cost_price,
                'product_cost_price' => $this?->product?->cost_price,
            ]);

            throw new CartItemPriceUnavailable('No valid CI price is available for this cart item.');
        }
        
        return $price;
    }

    public function getDisplayPrice(): float
    {
        $market = app(\App\Services\Pricing\MarketPriceContext::class)->market();

        if ($market === null) {
            throw new CartItemPriceUnavailable('A shopping market must be selected before displaying this cart item price.');
        }

        $converted = app(\App\Services\Currency\MarketMoneyService::class)
            ->tryConvertFromUsd($this->getSinglePrice(), $market);

        if ($converted === null) {
            throw new CartItemPriceUnavailable('The market currency conversion for this cart item is unavailable.');
        }

        return $converted;
    }

    /**
     * Server-side market eligibility, checked on every price lookup so cart
     * totals, checkout and payment all fail closed for hidden products.
     */
    public function isAvailableInMarket(string $market): bool
    {
        return $this->product !== null && $this->product->isAvailableInMarket($market);
    }

    /** @return array{price:?float,reason:?string} */
    public function marketPriceResult(): array
    {
        $context = app(\App\Services\Pricing\MarketPriceContext::class);
        $market = $context->market();

        if ($market === null) {
            return ['price' => null, 'reason' => 'market_required'];
        }

        if (! $this->isAvailableInMarket($market)) {
            return ['price' => null, 'reason' => 'product_unavailable_in_market'];
        }

        if ($context->isUae()) {
            if ($this->product === null) {
                return ['price' => null, 'reason' => 'product_unavailable'];
            }

            $price = $this->variant !== null
                ? $context->tryPriceForVariant($this->variant, $this->product)
                : $context->tryPriceForProduct($this->product);

            if ($price !== null && app(\App\Services\Currency\MarketMoneyService::class)
                ->tryConvertFromUsd($price, $market) === null) {
                return ['price' => null, 'reason' => 'market_fx_unconfigured'];
            }

            return $price === null
                ? ['price' => null, 'reason' => 'market_price_unavailable']
                : ['price' => $price, 'reason' => null];
        }

        try {
            return ['price' => $this->getSinglePrice(), 'reason' => null];
        } catch (CartItemPriceUnavailable) {
            return ['price' => null, 'reason' => 'market_price_unavailable'];
        }
    }


}

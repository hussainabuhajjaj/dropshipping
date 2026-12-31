<?php

namespace App\Http\Resources\User;

use App\Support\ResolvesStorefrontVariantLabels;
use App\Support\VariantLabel;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class CartResource extends JsonResource
{
    use ResolvesStorefrontVariantLabels;

    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $marketContext = app(\App\Services\Pricing\MarketPriceContext::class);
        $market = $marketContext->market();
        $product = $this->product;
        $variant = $this->variant;
        $attributes = is_array($product?->attributes ?? null) ? $product->attributes : [];
        $variantTitle = $variant
            ? VariantLabel::display($this->resolveVariantDisplayTitle($variant, $variant->title, $product?->name))
            : null;
        $marketPrice = $this->resource->marketPriceResult();

        return [
            'id' => $this['id'],
            'product_id' => $this['product_id'],
            'variant_id' => $this['variant_id'],
            'fulfillment_provider_id' => $this['fulfillment_provider_id'],
            'quantity' => $this['quantity'],
            'stock_on_hand' => $this['stock_on_hand'],
            'category_id' => $product?->category_id,
            'slug' => $product?->slug,
            'name' => $product?->translationForLocale(app()->getLocale())?->name ?: $product?->name,
            'variant' => $variantTitle ?: $variant?->sku,
            'price' => $marketPrice['price'],
            'price_unavailable' => $marketPrice['price'] === null,
            'price_unavailable_reason' => $marketPrice['reason'],
            'compare_at_price' => app(\App\Services\Pricing\MarketPriceContext::class)->compareAtPrice($variant?->compare_at_price),
            'currency' => $market !== null
                ? app(\App\Services\Currency\MarketMoneyService::class)->currencyForMarket($market)
                : null,
            'market' => $market,
            'media' => $product?->images?->sortBy('position')->pluck('url')->values()->all() ?? [],
            'sku' => $variant?->sku,
            'cj_pid' => $attributes['cj_pid'] ?? null,
            'cj_vid' => $variant?->metadata['cj_vid'] ?? null,
        ];
    }
}

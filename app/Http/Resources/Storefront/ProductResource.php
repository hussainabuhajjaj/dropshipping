<?php

declare(strict_types=1);

namespace App\Http\Resources\Storefront;

use App\Domain\Products\Models\Product;
use App\Services\Currency\MarketMoneyService;
use App\Services\Pricing\MarketPriceContext;
use App\Services\Pricing\ProductCompareAtService as CompareAtService;
use App\Services\Storefront\HomeBuilderService;
use App\Support\ResolvesStorefrontVariantLabels;
use App\Support\StorefrontSpecs;
use App\Support\VariantLabel;
use Illuminate\Http\Request;

class ProductResource extends JsonResource
{
    use ResolvesStorefrontVariantLabels;

    protected bool $includeMeta = false;
    protected ?CompareAtService $compareAtService = null;

    public function toArray(Request $request): array
    {
        /** @var Product $product */
        $product = $this->resource;
        $homeBuilder = app(HomeBuilderService::class);
        $media = $product->images?->sortBy('position')->pluck('url')->values()->all() ?? [];
        $media = collect($media)
            ->map(fn ($url) => $homeBuilder->normalizeImage(is_string($url) ? $url : null))
            ->filter()
            ->values()
            ->all();
        $locale = app()->getLocale();
        $marketContext = app(MarketPriceContext::class);
        $isUae = $marketContext->isUae();
        $isCi = $marketContext->isCi();
        $variants = collect($product->variants ?? []);
        $variantPayload = $variants->map(function ($variant) use ($locale, $product, $homeBuilder, $isUae, $isCi) {
            $metadata = is_array($variant->metadata ?? null) ? $variant->metadata : [];
            $translations = is_array($metadata['translations'] ?? null) ? $metadata['translations'] : [];
            $localizedTitle = $translations[$locale]['title'] ?? null;
            $fullTitle = $localizedTitle ?: $variant->title;
            $displayTitle = VariantLabel::display($this->resolveVariantDisplayTitle($variant, $fullTitle, $product->name));
            $variantImage = $homeBuilder->normalizeImage($this->resolveStorefrontVariantImage($variant));
            $price = $isCi && $variant->price !== null ? (float) $variant->price : null;
            // Market-aware override (Phase 1 — UAE): CI keeps stored values.
            // UAE replaces them with the computed price. When the computation
            // is impossible the variant has NO price (never the stored CI one).
            if ($isUae) {
                $price = app(MarketPriceContext::class)->tryPriceForVariant($variant, $product);
            }
            $compareAt = app(MarketPriceContext::class)->compareAtPrice($variant->compare_at_price);
            $referencePrice = $this->compareAtService()->referencePrice(
                $price,
                $isCi && ! $isUae ? ($product->selling_price !== null ? (float) $product->selling_price : null) : null
            );

            $variantData = [
                'id' => $variant->id,
                'title' => $displayTitle,
                'full_title' => $fullTitle,
                'display_title' => $displayTitle,
                'options' => $this->normalizeStorefrontVariantOptions($variant),
                'variant_image' => $variantImage,
                'price' => $price ?? 0.0,
                'compare_at_price' => $this->displayCompareAt($referencePrice, $compareAt),
                'currency' => $variant->currency ?? $product->currency ?? 'USD',
                'stock_on_hand' => $variant->stock_on_hand,
                'low_stock_threshold' => $variant->low_stock_threshold,
            ];

            if (($isUae || ! $isCi) && $price === null) {
                $variantData['price_unavailable'] = true;
            }

            return $variantData;
        })->values()->all();

        $display = app(MarketPriceContext::class)->displayVariantAndPrice($product);

        $variantForDisplay = $display['variant'] !== null
            ? (collect($variantPayload)->firstWhere('id', $display['variant']->id) ?? null)
            : null;
        $price = $display['price'];
        $currency = $display['currency'] ?? $product->currency ?? 'USD';
        $compareAt = $variantForDisplay['compare_at_price'] ?? null;
        $priceUnavailable = $display['price_unavailable'];

        $translation = $product->translationForLocale($locale);

        $categoryName = $product->category?->name;
        if ($product->category && method_exists($product->category, 'translatedValue')) {
            $categoryName = $product->category->translatedValue('name', $locale);
        }

        $rating = $product->reviews_avg_rating !== null
            ? (float) $product->reviews_avg_rating
            : (float) ($product->rating ?? 0);
        $ratingCount = $product->reviews_count !== null
            ? (int) $product->reviews_count
            : 0;

        $data = [
            'id' => $product->id,
            'slug' => $product->slug,
            'name' => $translation?->name ?: $product->name,
            'code' => $product->code,
            'category' => $categoryName,
            'category_id' => $product->category_id,
            'description' => $translation?->description ?: $product->description,
            'media' => $media,
            'videos' => $product->cj_video_urls ?? [],
            'is_active' => (bool) $product->is_active,
            'rating' => round($rating, 1),
            'rating_count' => $ratingCount,
            'variants' => $variantPayload,
            'default_variant_id' => $variantForDisplay['id'] ?? null,
            'primary_variant_title' => $variantForDisplay['title'] ?? null,
            'price' => $price,
            'compare_at_price' => $compareAt,
            'currency' => $currency,
            'is_in_wishlist' => false,
        ];

        if ($priceUnavailable) {
            $data['price_unavailable'] = true;
            $data['price_unavailable_reason'] = 'market_price_unavailable';
        }

        // Disable backend conversion - handle it all on frontend
        // $converter = app(CurrencyConversionService::class);
        // $requestedCurrency = $this->resolveRequestedCurrency($request, $converter);
        // if ($requestedCurrency && $requestedCurrency !== $currency) {
        //     try {
        //         $data['price'] = $converter->convertAmount($data['price'], $currency, $requestedCurrency);
        //         $data['compare_at_price'] = $converter->convertAmount($data['compare_at_price'], $currency, $requestedCurrency);
        //         $data['currency'] = $requestedCurrency;

        //         $data['variants'] = collect($variantPayload)->map(function (array $variant) use ($converter, $requestedCurrency, $currency) {
        //             $baseCurrency = $variant['currency'] ?? $currency;
        //             $variant['price'] = $converter->convertAmount($variant['price'], $baseCurrency, $requestedCurrency);
        //             $variant['compare_at_price'] = $converter->convertAmount($variant['compare_at_price'], $baseCurrency, $requestedCurrency);
        //             $variant['currency'] = $requestedCurrency;
        //             return $variant;
        //         })->values()->all();
        //     } catch (\Throwable) {
        //         // Fall back to original currency when rate is not configured.
        //     }
        // }

        if ($this->includeMeta) {
            $data['lead_time_days'] = $product->shipping_estimate_days;
            $data['specs'] = StorefrontSpecs::fromAttributes(is_array($product->attributes) ? $product->attributes : []);
            $data['meta_title'] = $product->meta_title;
            $data['meta_description'] = $product->meta_description;
        }

        return $this->presentForCurrentMarket($data);
    }

    protected function displayCompareAt(?float $price, ?float $compareAt): ?float
    {
        return $this->compareAtService()->isDisplayWorthy($price, $compareAt)
            ? round((float) $compareAt, 2)
            : null;
    }

    protected function compareAtService(): CompareAtService
    {
        return $this->compareAtService ??= app(CompareAtService::class);
    }

    private function normalizeStorefrontVariantOptions(mixed $variant): ?array
    {
        $options = is_array($variant->options ?? null) ? $variant->options : [];
        $properties = is_array($options['properties'] ?? null) ? $options['properties'] : [];
        $merged = [...$properties];

        foreach ($options as $key => $value) {
            if ($key === 'properties' || ! is_scalar($value)) {
                continue;
            }

            $normalized = trim((string) $value);
            if ($normalized === '') {
                continue;
            }

            $merged[(string) $key] = $normalized;
        }

        return $merged === [] ? null : $merged;
    }

    private function resolveStorefrontVariantImage(mixed $variant): ?string
    {
        if (is_string($variant->variant_image ?? null) && trim($variant->variant_image) !== '') {
            return trim($variant->variant_image);
        }

        $metadata = is_array($variant->metadata ?? null) ? $variant->metadata : [];

        foreach ((array) data_get($metadata, 'raw.ae_sku_property_dtos', []) as $property) {
            if (! is_array($property)) {
                continue;
            }

            $image = $property['sku_image'] ?? $property['image_url'] ?? null;
            if (is_string($image) && trim($image) !== '') {
                return trim($image);
            }
        }

        return null;
    }

    /** @param array<string, mixed> $data */
    private function presentForCurrentMarket(array $data): array
    {
        $state = \App\Support\StorefrontMarket::resolveStorefrontState(request());
        if ($state['market'] === null) {
            $data['price'] = null;
            $data['compare_at_price'] = null;
            $data['currency'] = null;
            $data['market'] = null;
            $data['country'] = null;
            $data['price_unavailable'] = true;
            $data['price_unavailable_reason'] = 'market_required';
            $data['variants'] = collect($data['variants'] ?? [])->map(function (array $variant): array {
                $variant['price'] = null;
                $variant['compare_at_price'] = null;
                $variant['currency'] = null;
                $variant['price_unavailable'] = true;

                return $variant;
            })->all();

            return $data;
        }
        $context = app(MarketPriceContext::class);
        $money = app(MarketMoneyService::class);
        $market = $context->market();
        $currency = $money->currencyForMarket($market);

        $conversionUnavailable = false;
        $present = static function (mixed $amount) use ($money, $market, &$conversionUnavailable): mixed {
            if (! is_numeric($amount)) {
                return $amount;
            }

            $converted = $money->tryConvertFromUsd((float) $amount, $market);
            if ($converted === null) {
                $conversionUnavailable = true;
            }

            return $converted;
        };

        $data['price'] = $present($data['price'] ?? null);
        $data['compare_at_price'] = $present($data['compare_at_price'] ?? null);
        $data['currency'] = $currency;
        $data['market'] = $market;
        $data['country'] = $state['country'];
        $data['variants'] = collect($data['variants'] ?? [])->map(function (array $variant) use ($present, $currency): array {
            $variant['price'] = ! empty($variant['price_unavailable'])
                ? null
                : $present($variant['price'] ?? null);
            $variant['compare_at_price'] = $present($variant['compare_at_price'] ?? null);
            $variant['currency'] = $currency;

            return $variant;
        })->all();

        if (($data['price'] ?? null) === null && $conversionUnavailable) {
            $data['price_unavailable'] = true;
            $data['price_unavailable_reason'] = 'market_fx_unconfigured';
        }

        if ($conversionUnavailable) {
            $data['compare_at_price'] = null;
            $data['variants'] = collect($data['variants'])->map(function (array $variant): array {
                $variant['compare_at_price'] = null;
                $variant['price_unavailable'] = true;
                $variant['price_unavailable_reason'] = 'market_fx_unconfigured';

                return $variant;
            })->all();
        }

        return $data;
    }
}

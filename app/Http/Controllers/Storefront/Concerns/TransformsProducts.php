<?php

declare(strict_types=1);

namespace App\Http\Controllers\Storefront\Concerns;

use App\Domain\Products\Models\Product;
use App\Services\Currency\MarketMoneyService;
use App\Services\Pricing\MarketPriceContext;
use App\Services\Pricing\ProductCompareAtService as CompareAtService;
use App\Services\Storefront\HomeBuilderService;
use App\Support\ResolvesStorefrontVariantLabels;
use App\Support\StorefrontSpecs;
use App\Support\VariantLabel;
use Illuminate\Support\Str;

trait TransformsProducts
{
    use ResolvesStorefrontVariantLabels;

    protected ?CompareAtService $compareAtService = null;

    /**
     * Market-aware price for a product (Phase 1 — UAE). CI returns the stored
     * selling_price exactly as before; UAE computes without CI external
     * shipping. Returns null when no safe market price exists.
     */
    protected function marketProductPrice(Product $product): ?float
    {
        return app(MarketPriceContext::class)->tryPriceForProduct($product);
    }

    protected function marketVariantPrice(mixed $variant, Product $product): ?float
    {
        if ($variant === null) {
            return null;
        }

        return app(MarketPriceContext::class)->tryPriceForVariant($variant, $product);
    }

    protected function transformProduct(Product $product, bool $includeMeta = false): array
    {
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
            // Market-aware override: CI keeps the stored value untouched. UAE
            // replaces it with the computed price and never falls back to the
            // stored CI price when the computation is impossible.
            $price = $isUae
                ? $this->marketVariantPrice($variant, $product)
                : ($isCi && $variant->price !== null ? (float) $variant->price : null);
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
        $defaultVariant = $display['variant'] !== null
            ? (collect($variantPayload)->firstWhere('id', $display['variant']->id) ?? null)
            : null;
        $price = $display['price'] ?? 0.0;
        $currency = $display['currency'] ?? $product->currency ?? 'USD';
        $priceUnavailable = $display['price_unavailable'];

        $wishlist = collect(session('wishlist', []));

        $translation = $product->translationForLocale($locale);
        $categoryName = $product->category?->name;
        if ($product->category && method_exists($product->category, 'translatedValue')) {
            $categoryName = $product->category->translatedValue('name', $locale);
        }
        $categorySlug = $product->category?->slug;
        $categoryHref = $categorySlug
            ? '/categories/' . urlencode((string) $categorySlug)
            : ($product->category_id ? '/products?category=' . urlencode((string) $product->category_id) : '/products');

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
            'category_slug' => $categorySlug,
            'category_href' => $categoryHref,
            'description' => $translation?->description ?: $product->description,
            'media' => $media,
            'image' => $media[0] ?? null,
            'videos' => $product->cj_video_urls ?? [],
            'is_active' => (bool) $product->is_active,
            'rating' => round($rating, 1),
            'rating_count' => $ratingCount,
            'variants' => $variantPayload,
            // Raw option text => Arabic label. The options themselves stay raw: the picker matches on them.
            'option_labels' => $locale === 'ar' ? VariantLabel::map(array_column($variantPayload, 'options')) : [],
            'default_variant_id' => $defaultVariant['id'] ?? null,
            'primary_variant_title' => $defaultVariant['title'] ?? null,
            'price' => $price,
            'compare_at_price' => $defaultVariant['compare_at_price'] ?? null,
            'currency' => $currency,
            'is_in_wishlist' => $wishlist->contains($product->id),
            'href' => route('products.show', $product, false),
            'url' => route('products.show', $product, false),
            'shipping_estimate' => [
                'cost' => (float) (is_array($product->pricing_meta) ? ($product->pricing_meta['cj_shipping'] ?? 0) : 0),
                'days' => $product->shipping_estimate_days,
            ],
        ];

        if ($priceUnavailable) {
            $data['price_unavailable'] = true;
        }

        if ($includeMeta) {
            $data['variants'] = $variantPayload;
            $data['lead_time_days'] = $product->shipping_estimate_days;
            $data['specs'] = StorefrontSpecs::fromAttributes(is_array($product->attributes) ? $product->attributes : []);
            $data['meta_title'] = $product->meta_title;
            $data['meta_description'] = $product->meta_description;
            if ($locale === 'ar' && $translation?->name) {
                // The stored meta texts are English.
                $data['meta_title'] = $translation->name . ' | SIMBAZU';
                $data['meta_description'] = Str::limit(Str::squish(strip_tags(str_replace('<', ' <', (string) $translation->description))), 155);
            }
        }

        return $this->presentForCurrentMarket($data);
    }

    protected function displayCompareAt(?float $price, ?float $compareAt): ?float
    {
        return $this->compareAtService()->isDisplayWorthy($price, $compareAt)
            ? round((float) $compareAt, 2)
            : null;
    }

    /** @param array<string, mixed> $data */
    protected function presentForCurrentMarket(array $data): array
    {
        $state = \App\Support\StorefrontMarket::resolveStorefrontState(request());
        if ($state['market'] === null) {
            $data['price'] = null;
            $data['compare_at_price'] = null;
            $data['currency'] = null;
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
        $present = static fn (mixed $amount): mixed => ! is_numeric($amount) || (float) $amount === 0.0
            ? $amount
            : $money->convertFromUsd((float) $amount, $market);

        $data['price'] = $present($data['price'] ?? null);
        $data['compare_at_price'] = $present($data['compare_at_price'] ?? null);
        $data['currency'] = $currency;
        $data['variants'] = collect($data['variants'] ?? [])->map(function (array $variant) use ($present, $currency): array {
            $variant['price'] = $present($variant['price'] ?? null);
            $variant['compare_at_price'] = $present($variant['compare_at_price'] ?? null);
            $variant['currency'] = $currency;

            return $variant;
        })->all();

        return $data;
    }

    protected function compareAtService(): CompareAtService
    {
        return $this->compareAtService ??= app(CompareAtService::class);
    }

    protected function normalizeStorefrontVariantOptions(mixed $variant): ?array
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

    protected function resolveStorefrontVariantImage(mixed $variant): ?string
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

}

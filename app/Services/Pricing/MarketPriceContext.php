<?php

declare(strict_types=1);

namespace App\Services\Pricing;

use App\Domain\Products\Models\Product;
use App\Domain\Products\Models\ProductVariant;
use App\Support\StorefrontMarket;

/**
 * Request-scoped market price context.
 *
 * Holds the browsing country for the current storefront request and caches
 * resolved prices per product / variant. Checkout explicitly pins this to the
 * shipping destination before asking for prices.
 */
final class MarketPriceContext
{
    private ?string $country = null;

    private bool $resolved = false;

    /** @var array<string, float> */
    private array $priceCache = [];

    public function __construct(private readonly MarketPriceResolver $resolver)
    {
    }

    public function setCountry(?string $country): void
    {
        $country = strtoupper(trim((string) $country));

        $country = $country !== '' && StorefrontMarket::marketForCountry($country) !== null
            ? $country
            : null;

        if ($this->country !== $country) {
            $this->country = $country;
            $this->priceCache = [];
        }

        $this->resolved = true;

    }

    public function country(): ?string
    {
        return $this->resolved
            ? $this->country
            : StorefrontMarket::resolveStorefrontState(request())['country'];
    }

    public function market(): ?string
    {
        return StorefrontMarket::marketForCountry($this->country());
    }

    public function isCi(): bool
    {
        return $this->market() === StorefrontMarket::CI;
    }

    public function isUae(): bool
    {
        return $this->market() === StorefrontMarket::UAE;
    }

    /**
     * Stored compare-at ("was") prices are built from CI prices, so the UAE shows none
     * rather than a discount that never existed there.
     */
    public function compareAtPrice(mixed $stored): ?float
    {
        return is_numeric($stored) && ! $this->isUae() ? (float) $stored : null;
    }

    public function priceForProduct(Product $product): float
    {
        $country = $this->requireCountry();
        $key = 'p:'.$product->id.':'.$country;

        return $this->priceCache[$key] ??= $this->resolver->priceForProduct($product, $country);
    }

    public function priceForVariant(ProductVariant $variant, Product $product): float
    {
        $country = $this->requireCountry();
        $key = 'v:'.$variant->id.':'.$country;

        return $this->priceCache[$key] ??= $this->resolver->priceForVariant($variant, $product, $country);
    }

    /**
     * Resolve a variant price when the underlying resolver cannot compute a
     * UAE price (missing cost/weight metadata). Returns null instead of
     * throwing so listing/product-page rendering can degrade gracefully while
     * logging the reason. Checkout must use the strict methods instead.
     */
    public function tryPriceForVariant(ProductVariant $variant, Product $product): ?float
    {
        try {
            return $this->priceForVariant($variant, $product);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Market price unavailable for variant', [
                'product_id' => $product->id,
                'variant_id' => $variant->id,
                'country' => $this->country(),
                'reason' => $e->getMessage(),
            ]);

            return null;
        }
    }

    public function tryPriceForProduct(Product $product): ?float
    {
        $country = $this->country();
        if ($country === null) {
            return null;
        }

        $key = 'p:'.$product->id.':'.$country;
        if (array_key_exists($key, $this->priceCache)) {
            return $this->priceCache[$key];
        }

        try {
            return $this->priceForProduct($product);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Market price unavailable for product', [
                'product_id' => $product->id,
                'country' => $country,
                'reason' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * Resolve the single presentation variant + canonical USD price for a
     * product, so web (TransformsProducts) and mobile (ProductResource)
     * render the SAME variant at the SAME price.
     *
     * Rule (existing, formerly only in ProductResource): the cheapest PRICED
     * variant wins; the product-level price is used only when it is strictly
     * lower or no variant is priced. Unpriced variants (null market price,
     * the `price_unavailable` case) are excluded. This is presentation-only —
     * it never changes the variant a customer explicitly adds to cart.
     *
     * @return array{variant: ?ProductVariant, price: ?float, currency: ?string, price_unavailable: bool}
     */
    public function displayVariantAndPrice(Product $product): array
    {
        $isCi = $this->isCi();
        $isUae = $this->isUae();

        $pricedVariants = collect($product->variants ?? [])
            ->map(fn (ProductVariant $variant) => [
                'variant' => $variant,
                'price' => $this->variantUsdPrice($variant, $product),
            ])
            // A zero price is an unpriced import, never a real offer.
            ->filter(fn (array $entry) => $entry['price'] !== null && $entry['price'] > 0)
            ->sortBy('price')
            ->values();

        $displayVariant = $pricedVariants->first()['variant'] ?? null;
        $variantPrice = $pricedVariants->first()['price'] ?? null;

        $productPrice = $isUae
            ? $this->tryPriceForProduct($product)
            : ($isCi && (float) $product->selling_price > 0 ? (float) $product->selling_price : null);

        $price = null;
        $currency = $product->currency ?? 'USD';
        $variantForDisplay = null;

        // A product with buyable options shows its cheapest option: the product-level price
        // is often stale and would advertise a price no variant can be bought at.
        if ($productPrice !== null && $variantPrice === null) {
            $price = $productPrice;
            $currency = $product->currency ?? 'USD';
            $variantForDisplay = null;
        } elseif ($variantPrice !== null) {
            $price = $variantPrice;
            $currency = $displayVariant->currency ?? $product->currency ?? 'USD';
            $variantForDisplay = $displayVariant;
        }

        return [
            'variant' => $variantForDisplay,
            'price' => $price,
            'currency' => $currency,
            'price_unavailable' => ! $isCi && $price === null,
        ];
    }

    /**
     * Canonical USD price for a variant in the current market. CI returns the
     * stored variant price (or null when unpriced); UAE computes via the
     * resolver and returns null when unavailable; unknown market returns null.
     */
    private function variantUsdPrice(ProductVariant $variant, Product $product): ?float
    {
        if ($this->isUae()) {
            return $this->tryPriceForVariant($variant, $product);
        }

        if ($this->isCi()) {
            return $variant->price !== null ? (float) $variant->price : null;
        }

        return null;
    }

    private function requireCountry(): string
    {
        return $this->country() ?? throw new \LogicException('A browsing market must be selected before resolving a market price.');
    }
}

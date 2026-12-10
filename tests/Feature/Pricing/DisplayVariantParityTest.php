<?php

declare(strict_types=1);

namespace Tests\Feature\Pricing;

use App\Domain\Products\Models\Product;
use App\Domain\Products\Models\ProductVariant;
use App\Http\Controllers\Storefront\Concerns\TransformsProducts;
use App\Http\Middleware\ResolveStorefrontMarket;
use App\Http\Resources\Storefront\ProductResource;
use App\Services\Pricing\MarketPriceContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * P2.1 — one canonical display-variant/display-price rule across web
 * (TransformsProducts) and mobile (ProductResource).
 */
class DisplayVariantParityTest extends TestCase
{
    use RefreshDatabase;

    private int $skuCounter = 0;

    private function setMarket(string $country, string $market, string $currency): void
    {
        request()->attributes->set(ResolveStorefrontMarket::REQUEST_ATTRIBUTE, [
            'country' => $country,
            'market' => $market,
            'currency' => $currency,
            'source' => 'manual',
            'selection_required' => false,
        ]);

        app(MarketPriceContext::class)->setCountry($country);
    }

    private function variant(int $productId, array $overrides = []): ProductVariant
    {
        $this->skuCounter++;

        return ProductVariant::create(array_merge([
            'product_id' => $productId,
            'title' => 'Variant',
            'sku' => 'SKU-'.$this->skuCounter,
            'currency' => 'USD',
            'price' => 0,
        ], $overrides));
    }

    private function transform(Product $product): array
    {
        return (new class {
            use TransformsProducts;

            public function run(Product $product): array
            {
                return $this->transformProduct($product);
            }
        })->run($product);
    }

    public function test_ci_zero_product_price_falls_back_to_priced_variant(): void
    {
        $product = Product::create([
            'name' => 'Zero Price Import',
            'selling_price' => 0,
            'currency' => 'XOF',
        ]);

        $this->variant($product->id, ['title' => 'Unpriced', 'price' => 0, 'currency' => 'XOF']);
        $this->variant($product->id, ['title' => 'Priced', 'price' => 40800, 'currency' => 'XOF']);

        $product->load('variants');

        $this->setMarket('CI', 'ci', 'XOF');

        $display = app(MarketPriceContext::class)->displayVariantAndPrice($product);

        $this->assertSame(40800.0, (float) $display['price']);
        $this->assertSame('Priced', $display['variant']?->title);
    }

    public function test_ci_display_variant_is_cheapest_priced(): void
    {
        $product = Product::create([
            'name' => 'Parity Test',
            'selling_price' => 100,
            'currency' => 'USD',
        ]);

        $this->variant($product->id, ['title' => 'Expensive', 'price' => 50]);
        $this->variant($product->id, ['title' => 'Cheapest', 'price' => 30]);

        $product->load('variants');

        $this->setMarket('CI', 'ci', 'XOF');

        $display = app(MarketPriceContext::class)->displayVariantAndPrice($product);

        $this->assertNotNull($display['variant'], 'A priced variant must be selected.');
        $this->assertSame('Cheapest', $display['variant']->title);
        $this->assertSame(30.0, $display['price']);
        $this->assertFalse($display['price_unavailable']);
    }

    public function test_cheapest_option_wins_over_a_lower_product_level_price(): void
    {
        $product = Product::create([
            'name' => 'Stale product price',
            'selling_price' => 10,
            'currency' => 'USD',
        ]);

        $this->variant($product->id, ['title' => 'Variant A', 'price' => 50]);
        $this->variant($product->id, ['title' => 'Variant B', 'price' => 30]);

        $product->load('variants');

        $this->setMarket('CI', 'ci', 'XOF');

        $display = app(MarketPriceContext::class)->displayVariantAndPrice($product);

        $this->assertSame('Variant B', $display['variant']?->title, 'Shoppers must be able to buy at the advertised price.');
        $this->assertSame(30.0, $display['price']);
    }

    public function test_product_level_price_is_used_when_no_option_is_priced(): void
    {
        $product = Product::create([
            'name' => 'Simple product',
            'selling_price' => 10,
            'currency' => 'USD',
        ]);

        $this->variant($product->id, ['title' => 'Unpriced', 'price' => 0]);

        $product->load('variants');

        $this->setMarket('CI', 'ci', 'XOF');

        $display = app(MarketPriceContext::class)->displayVariantAndPrice($product);

        $this->assertNull($display['variant']);
        $this->assertSame(10.0, $display['price']);
    }

    public function test_web_and_mobile_choose_same_display_variant_and_price(): void
    {
        $product = Product::create([
            'name' => 'Parity',
            'selling_price' => 100,
            'currency' => 'USD',
        ]);

        $this->variant($product->id, ['title' => 'A', 'price' => 80]);
        $this->variant($product->id, ['title' => 'B', 'price' => 40]);
        $this->variant($product->id, ['title' => 'C', 'price' => 60]);

        $product->load('variants');

        $this->setMarket('CI', 'ci', 'XOF');

        $web = $this->transform($product);
        $mobile = (new ProductResource($product))->toArray(request());

        $this->assertSame($web['default_variant_id'], $mobile['default_variant_id'], 'Web and mobile must choose the same display variant.');
        $this->assertSame($web['price'], $mobile['price'], 'Web and mobile must produce the same price.');
        $this->assertSame('B', $web['primary_variant_title']);
        $this->assertSame(40.0, app(MarketPriceContext::class)->displayVariantAndPrice($product)['price'], 'Canonical USD display price must be the cheapest variant price.');
    }

    public function test_uae_display_variant_is_cheapest_computed_variant(): void
    {
        $product = Product::create([
            'name' => 'UAE Parity',
            'currency' => 'USD',
            'cost_price' => 10,
            'pricing_meta' => [
                'cj_shipping' => 2,
                'weight_kg' => 0.5,
                'margin_used' => 0.5,
                'category_multiplier' => 1.0,
            ],
        ]);

        $this->variant($product->id, ['title' => 'Costly', 'cost_price' => 12, 'weight_grams' => 500]);
        $this->variant($product->id, ['title' => 'Cheap', 'cost_price' => 6, 'weight_grams' => 500]);

        $product->load('variants');

        $this->setMarket('AE', 'uae', 'AED');

        $display = app(MarketPriceContext::class)->displayVariantAndPrice($product);

        $this->assertNotNull($display['variant']);
        $this->assertSame('Cheap', $display['variant']->title, 'Cheapest UAE-computed variant must be selected.');
        // (cost 6 + cj_shipping 2) * (1 + 0.5) = 12.0
        $this->assertSame(12.0, $display['price']);
    }

    public function test_uae_unavailable_variant_yields_no_price(): void
    {
        $product = Product::create([
            'name' => 'UAE no cost',
            'currency' => 'USD',
            'cost_price' => 0,
            'pricing_meta' => ['weight_kg' => 0.5],
        ]);

        $this->variant($product->id, ['cost_price' => 0, 'weight_grams' => 500]);

        $product->load('variants');

        $this->setMarket('AE', 'uae', 'AED');

        $display = app(MarketPriceContext::class)->displayVariantAndPrice($product);

        $this->assertNull($display['variant']);
        $this->assertNull($display['price']);
        $this->assertTrue($display['price_unavailable']);
    }

    public function test_payloads_default_to_the_cheapest_option_even_when_product_price_is_lower(): void
    {
        $product = Product::create([
            'name' => 'Default option',
            'selling_price' => 20,
            'currency' => 'USD',
        ]);

        $cheapest = $this->variant($product->id, ['title' => 'A', 'price' => 40]);
        $this->variant($product->id, ['title' => 'B', 'price' => 50]);

        $product->load('variants');

        $this->setMarket('CI', 'ci', 'XOF');

        $web = $this->transform($product);
        $mobile = (new ProductResource($product))->toArray(request());

        $this->assertSame($cheapest->id, $web['default_variant_id']);
        $this->assertSame($cheapest->id, $mobile['default_variant_id']);
    }
}

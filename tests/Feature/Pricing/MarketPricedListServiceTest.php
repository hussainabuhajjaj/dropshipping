<?php

declare(strict_types=1);

namespace Tests\Feature\Pricing;

use App\Domain\Products\Models\Product;
use App\Domain\Products\Models\ProductVariant;
use App\Http\Middleware\ResolveStorefrontMarket;
use App\Models\Category;
use App\Models\StorefrontCollection;
use App\Services\Currency\MarketMoneyService;
use App\Services\Pricing\MarketPriceContext;
use App\Services\Storefront\MarketPricedListService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/**
 * P2.2 — UAE category/product/mobile filtering and price sorting use the same
 * canonical runtime market price as the displayed price.
 *
 * Fixtures deliberately set stored CI prices (selling_price / variant.price) to
 * values that produce a DIFFERENT order/result from the UAE runtime price
 * (cost + cj_shipping) * (1 + margin), so these tests fail if the stored CI
 * price is used instead of the runtime price.
 */
class MarketPricedListServiceTest extends TestCase
{
    use RefreshDatabase;

    private int $skuCounter = 0;

    protected function setUp(): void
    {
        parent::setUp();

        config(['currency.rates.USD_AED' => 3.6725]);

        // uaePrice() logs per resolution; suppress to keep fixtures fast.
        Log::spy();
    }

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
            'weight_grams' => 500,
        ], $overrides));
    }

    /**
     * Product whose UAE runtime price = (cost + 2) * 1.5. The stored selling
     * price is set independently so stored and runtime prices diverge.
     */
    private function makeProduct(string $name, float $cost, float $sellingPrice): Product
    {
        $product = Product::create([
            'available_uae' => true,
            'name' => $name,
            'currency' => 'USD',
            'selling_price' => $sellingPrice,
            'cost_price' => $cost,
            'pricing_meta' => [
                'cj_shipping' => 2,
                'weight_kg' => 0.5,
                'margin_used' => 0.5,
                'category_multiplier' => 1.0,
            ],
        ]);

        $this->variant($product->id, ['title' => $name.' variant', 'cost_price' => $cost, 'price' => $sellingPrice]);

        return $product->fresh('variants');
    }

    private function aed(float $usd): float
    {
        return app(MarketMoneyService::class)->convertFromUsd($usd, 'uae');
    }

    /**
     * @param  array<int, Product>  $products
     * @return array<int, int> product ids in the returned page order
     */
    private function paginate(array $products, ?float $min, ?float $max, ?string $sort, int $perPage = 18, int $page = 1): array
    {
        $ids = collect($products)->pluck('id')->all();
        $query = Product::query()->whereIn('id', $ids)->with('variants');

        $paginator = app(MarketPricedListService::class)->paginate($query, $min, $max, $sort, $perPage, $page);

        return $paginator->getCollection()->pluck('id')->all();
    }

    public function test_uae_price_asc_sort_uses_runtime_price(): void
    {
        $this->setMarket('AE', 'uae', 'AED');

        // Runtime UAE prices: A = (6+2)*1.5 = 12, B = (10+2)*1.5 = 18, C = (20+2)*1.5 = 33.
        // Stored selling prices are the REVERSE (A=100, B=50, C=1), so a stored-price
        // sort would return [C, B, A] while the runtime sort must return [A, B, C].
        $a = $this->makeProduct('A', 6, 100);
        $b = $this->makeProduct('B', 10, 50);
        $c = $this->makeProduct('C', 20, 1);

        $ids = $this->paginate([$a, $b, $c], null, null, 'price_asc');

        $this->assertSame([$a->id, $b->id, $c->id], $ids, 'UAE ascending sort must follow runtime price, not stored selling_price.');
    }

    public function test_uae_price_desc_sort_uses_runtime_price(): void
    {
        $this->setMarket('AE', 'uae', 'AED');

        $a = $this->makeProduct('A', 6, 100);
        $b = $this->makeProduct('B', 10, 50);
        $c = $this->makeProduct('C', 20, 1);

        $ids = $this->paginate([$a, $b, $c], null, null, 'price_desc');

        $this->assertSame([$c->id, $b->id, $a->id], $ids, 'UAE descending sort must follow runtime price.');
    }

    public function test_uae_min_price_filter_uses_runtime_price(): void
    {
        $this->setMarket('AE', 'uae', 'AED');

        // runtime: A=12, B=18, C=33. stored: A=100, B=50, C=1.
        $a = $this->makeProduct('A', 6, 100);
        $b = $this->makeProduct('B', 10, 50);
        $c = $this->makeProduct('C', 20, 1);

        // min = 18 AED -> include B and C (runtime >= 18), exclude A (12).
        $ids = $this->paginate([$a, $b, $c], $this->aed(18), null, 'newest');

        $this->assertSame([$b->id, $c->id], $ids, 'UAE min filter must use runtime price, not stored selling_price.');
    }

    public function test_uae_max_price_filter_uses_runtime_price(): void
    {
        $this->setMarket('AE', 'uae', 'AED');

        $a = $this->makeProduct('A', 6, 100);
        $b = $this->makeProduct('B', 10, 50);
        $c = $this->makeProduct('C', 20, 1);

        // max = 18 AED -> include A (12) and B (18), exclude C (33).
        $ids = $this->paginate([$a, $b, $c], null, $this->aed(18), 'newest');

        $this->assertSame([$a->id, $b->id], $ids, 'UAE max filter must use runtime price.');
    }

    public function test_uae_cheapest_variant_is_the_filter_sort_key(): void
    {
        $this->setMarket('AE', 'uae', 'AED');

        $product = Product::create([
            'available_uae' => true,
            'name' => 'Multi-variant',
            'currency' => 'USD',
            'selling_price' => 1, // stored CI (cheap) must NOT be the key
            'cost_price' => 100, // product-level UAE price (high) must NOT win
            'pricing_meta' => [
                'cj_shipping' => 2,
                'weight_kg' => 0.5,
                'margin_used' => 0.5,
                'category_multiplier' => 1.0,
            ],
        ]);

        // Variant costs: expensive 60 -> UAE 93, cheapest 6 -> UAE 12, medium 20 -> UAE 33.
        $this->variant($product->id, ['title' => 'Expensive', 'cost_price' => 60, 'price' => 90]);
        $this->variant($product->id, ['title' => 'Cheapest', 'cost_price' => 6, 'price' => 40]);
        $this->variant($product->id, ['title' => 'Medium', 'cost_price' => 20, 'price' => 50]);

        $product->load('variants');

        $ids = $this->paginate([$product], null, null, 'price_asc');

        // The single product is returned; its sort key is its cheapest runtime
        // variant (12), so it must sort before a product with runtime price 18.
        $other = $this->makeProduct('Other', 10, 5); // runtime 18
        $ids = $this->paginate([$product, $other], null, null, 'price_asc');

        $this->assertSame([$product->id, $other->id], $ids, 'Cheapest runtime variant must be the sort key.');
    }

    public function test_uae_sorts_by_cheapest_option_not_a_lower_product_level_price(): void
    {
        $this->setMarket('AE', 'uae', 'AED');

        // Product-level UAE cost 6 -> 12; its only variant costs 60 -> 93.
        // The buyable option is what shoppers pay, so the sort key is 93.
        $product = Product::create([
            'available_uae' => true,
            'name' => 'Option priced',
            'currency' => 'USD',
            'selling_price' => 100,
            'cost_price' => 6,
            'pricing_meta' => [
                'cj_shipping' => 2,
                'weight_kg' => 0.5,
                'margin_used' => 0.5,
                'category_multiplier' => 1.0,
            ],
        ]);

        $this->variant($product->id, ['title' => 'Variant', 'cost_price' => 60, 'price' => 90]);

        $product->load('variants');

        $other = $this->makeProduct('Other', 10, 5); // runtime 18

        $ids = $this->paginate([$product, $other], null, null, 'price_asc');

        $this->assertSame([$other->id, $product->id], $ids, 'The cheapest option (93) sorts after the other product (18).');
    }

    public function test_uae_unavailable_price_is_excluded_from_filter_and_sorted_last(): void
    {
        $this->setMarket('AE', 'uae', 'AED');

        // No valid cost -> UAE price unavailable.
        $unavailable = Product::create([
            'available_uae' => true,
            'name' => 'Unavailable',
            'currency' => 'USD',
            'selling_price' => 1,
            'cost_price' => 0,
            'pricing_meta' => ['weight_kg' => 0.5],
        ]);
        $this->variant($unavailable->id, ['cost_price' => 0]);
        $unavailable->load('variants');

        $available = $this->makeProduct('Available', 10, 50); // runtime 18

        // Filter: unavailable must be excluded.
        $ids = $this->paginate([$available, $unavailable], $this->aed(0), null, 'newest');
        $this->assertSame([$available->id], $ids, 'Unavailable price must be excluded from min-price filtering.');

        // Sort ascending: unavailable must be placed last.
        $ids = $this->paginate([$available, $unavailable], null, null, 'price_asc');
        $this->assertSame([$available->id, $unavailable->id], $ids, 'Unavailable price must sort last in ascending order.');

        // Sort descending: unavailable must still be placed last.
        $ids = $this->paginate([$available, $unavailable], null, null, 'price_desc');
        $this->assertSame([$available->id, $unavailable->id], $ids, 'Unavailable price must sort last in descending order.');
    }

    public function test_uae_pagination_is_correct_across_chunk_boundary(): void
    {
        $this->setMarket('AE', 'uae', 'AED');

        // 255 products forces the 250-row chunk boundary. Runtime UAE price is
        // monotonically increasing with cost; stored selling_price is reversed.
        $products = [];
        for ($i = 1; $i <= 255; $i++) {
            $products[] = $this->makeProduct("P{$i}", (float) $i, (float) (10000 - $i));
        }

        $ids = collect($products)->pluck('id')->all();
        $query = Product::query()->whereIn('id', $ids)->with('variants');

        $service = app(MarketPricedListService::class);

        $page1 = $service->paginate($query, null, null, 'price_asc', 18, 1);
        $page2 = $service->paginate($query, null, null, 'price_asc', 18, 2);

        $this->assertSame(255, $page1->total(), 'Total must reflect all products.');
        $this->assertSame(15, $page1->lastPage());

        // Page 1 = cheapest 18 runtime prices -> P1..P18.
        $this->assertSame(collect($products)->slice(0, 18)->pluck('id')->all(), $page1->getCollection()->pluck('id')->all());

        // Page 2 = next 18 -> P19..P36.
        $this->assertSame(collect($products)->slice(18, 18)->pluck('id')->all(), $page2->getCollection()->pluck('id')->all());

        // No overlap or gap between pages.
        $page1Ids = $page1->getCollection()->pluck('id')->all();
        $page2Ids = $page2->getCollection()->pluck('id')->all();
        $this->assertSame([], array_intersect($page1Ids, $page2Ids), 'Pages must not duplicate products.');
        $this->assertCount(36, array_merge($page1Ids, $page2Ids), 'Pages must not skip products.');
    }

    public function test_ci_price_range_scope_still_filters_by_selling_price(): void
    {
        $this->setMarket('CI', 'ci', 'XOF');

        // CI: the priceRange scope (stored selling_price) is the canonical
        // filter. The shared service must NOT be involved. This guards the CI
        // path against regression from the P2.2 guards.
        $cheap = Product::create(['name' => 'Cheap CI', 'currency' => 'USD', 'selling_price' => 10]);
        $expensive = Product::create(['name' => 'Expensive CI', 'currency' => 'USD', 'selling_price' => 100]);

        $ids = Product::query()
            ->whereIn('id', [$cheap->id, $expensive->id])
            ->priceRange(50, null)
            ->pluck('id')
            ->all();

        $this->assertSame([$expensive->id], array_map('intval', $ids), 'CI min-price filter must still use stored selling_price.');
    }

    public function test_uae_deep_page_sort_is_globally_correct_across_chunks(): void
    {
        $this->setMarket('AE', 'uae', 'AED');

        // 520 products -> 3 chunks of 250. Costs are a shuffled permutation of
        // 1..520 so runtime UAE prices are scattered relative to insertion order.
        $products = [];
        for ($i = 0; $i < 520; $i++) {
            $cost = (($i * 37) % 520) + 1; // 37 coprime to 520 -> bijection over 1..520
            $products[] = $this->makeProduct("P{$i}", (float) $cost, (float) (10000 - $cost));
        }

        $ids = collect($products)->pluck('id')->all();
        $query = Product::query()->whereIn('id', $ids)->with('variants');
        $service = app(MarketPricedListService::class);

        // Deep page 20 (perPage 18) -> global positions 342..359.
        $page = $service->paginate($query, null, null, 'price_asc', 18, 20);

        $this->assertSame(520, $page->total(), 'Total must be the full candidate count.');
        $this->assertSame(29, $page->lastPage(), 'last_page = ceil(520/18).');

        $ascending = collect($products)->sortBy(fn (Product $p) => (float) $p->cost_price)->values();
        $this->assertSame(
            $ascending->slice(342, 18)->pluck('id')->all(),
            $page->getCollection()->pluck('id')->all(),
            'Ascending deep page must be the exact globally-sorted slice.',
        );

        // Descending must also be globally correct.
        $pageDesc = $service->paginate($query, null, null, 'price_desc', 18, 20);
        $descending = collect($products)->sortByDesc(fn (Product $p) => (float) $p->cost_price)->values();
        $this->assertSame(
            $descending->slice(342, 18)->pluck('id')->all(),
            $pageDesc->getCollection()->pluck('id')->all(),
            'Descending deep page must be the exact globally-sorted slice.',
        );
    }

    public function test_hybrid_collection_uae_price_sort_uses_runtime_price(): void
    {
        $this->setMarket('AE', 'uae', 'AED');

        $category = Category::create(['name' => 'Hybrid Cat', 'slug' => 'hybrid-cat', 'is_active' => true]);

        // Runtime: manual 12, rule1 18, rule2 33. Stored selling_price reversed.
        $manual = $this->makeProduct('Manual', 6, 100);
        $rule1 = $this->makeProduct('Rule1', 10, 1);
        $rule2 = $this->makeProduct('Rule2', 20, 2);
        $rule1->update(['category_id' => $category->id]);
        $rule2->update(['category_id' => $category->id]);

        $collection = StorefrontCollection::create([
            'market' => 'all',
            'title' => 'Hybrid',
            'slug' => 'hybrid-test',
            'is_active' => true,
            'selection_mode' => 'hybrid',
            'rules' => ['category_ids' => [$category->id]],
        ]);
        $collection->products()->attach($manual->id, ['position' => 1]);

        $paginator = $collection->paginateFilteredProducts(['sort' => 'price_asc'], 'en', 18, 1);

        $this->assertSame(
            [$manual->id, $rule1->id, $rule2->id],
            $paginator->getCollection()->pluck('id')->all(),
            'Hybrid UAE price sort must use runtime price, not stored selling_price.',
        );
    }

    public function test_hybrid_collection_uae_price_filter_uses_runtime_price(): void
    {
        $this->setMarket('AE', 'uae', 'AED');

        $category = Category::create(['name' => 'Hybrid Cat', 'slug' => 'hybrid-cat', 'is_active' => true]);

        // Runtime: manual 12 (excluded by min 18), rule1 18, rule2 33.
        $manual = $this->makeProduct('Manual', 6, 100); // stored 100 would WRONGLY pass a stored filter
        $rule1 = $this->makeProduct('Rule1', 10, 1);
        $rule2 = $this->makeProduct('Rule2', 20, 2);
        $rule1->update(['category_id' => $category->id]);
        $rule2->update(['category_id' => $category->id]);

        $collection = StorefrontCollection::create([
            'market' => 'all',
            'title' => 'Hybrid',
            'slug' => 'hybrid-filter',
            'is_active' => true,
            'selection_mode' => 'hybrid',
            'rules' => ['category_ids' => [$category->id]],
        ]);
        $collection->products()->attach($manual->id, ['position' => 1]);

        $paginator = $collection->paginateFilteredProducts([
            'min_price' => $this->aed(18),
            'sort' => 'price_asc',
        ], 'en', 18, 1);

        $this->assertSame(
            [$rule1->id, $rule2->id],
            $paginator->getCollection()->pluck('id')->all(),
            'Hybrid UAE min filter must exclude by runtime price, not stored selling_price.',
        );
    }
}

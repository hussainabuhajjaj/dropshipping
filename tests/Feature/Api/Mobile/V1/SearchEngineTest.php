<?php

declare(strict_types=1);

namespace Tests\Feature\Api\Mobile\V1;

use App\Models\Category;
use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** The app's search uses the same engine (Typesense) as the website, with the database as fallback. */
class SearchEngineTest extends TestCase
{
    use RefreshDatabase;

    private Product $gold;
    private Product $silver;
    private Product $vibrator;

    protected function setUp(): void
    {
        parent::setUp();
        config(['typesense' => [
            'enabled' => true, 'collection' => 'products', 'api_key' => 'k', 'connection_timeout_seconds' => 2,
            'nodes' => [['host' => 'ts.test', 'port' => 8108, 'protocol' => 'http']],
            'nearest_node' => ['host' => 'ts.test', 'port' => 8108, 'protocol' => 'http'],
        ]]);
        $category = Category::factory()->create();
        $this->gold = Product::factory()->create(['category_id' => $category->id, 'is_active' => true, 'name' => 'Gold Watch', 'selling_price' => 50]);
        $this->silver = Product::factory()->create(['category_id' => $category->id, 'is_active' => true, 'name' => 'Silver Watch', 'selling_price' => 50]);
        // Matches "watch" in the database (its description), but the engine leaves it out.
        $this->vibrator = Product::factory()->create(['category_id' => $category->id, 'is_active' => true, 'name' => 'Rotating Vibrator', 'description' => 'Smart watch app control', 'selling_price' => 50]);
    }

    /** The engine finds these products, in this order. */
    private function engineFinds(Product ...$products): void
    {
        Http::fake(['ts.test:8108/collections/products/documents/search*' => Http::response([
            'found' => count($products),
            'hits' => array_map(fn (Product $p) => ['document' => ['id' => (string) $p->id]], $products),
        ])]);
    }


    public function test_search_screen_uses_engine_matches_in_engine_order(): void
    {
        $this->engineFinds($this->silver, $this->gold);

        $ids = collect($this->getJson('/api/mobile/v1/search?q=watch&country=CI')->assertOk()->json('data.products'))->pluck('id')->all();

        $this->assertSame([$this->silver->id, $this->gold->id], $ids);
    }

    public function test_product_list_search_uses_engine_order_for_trending_and_own_sort_otherwise(): void
    {
        $this->engineFinds($this->silver, $this->gold);

        $trending = collect($this->getJson('/api/mobile/v1/products?q=watch&sort=popular&country=CI')->assertOk()->json('data'))->pluck('id')->all();
        $this->assertSame([$this->silver->id, $this->gold->id], $trending);

        $this->gold->forceFill(['created_at' => now()->addDay()])->save();
        $newest = collect($this->getJson('/api/mobile/v1/products?q=watch&sort=newest&country=CI')->assertOk()->json('data'))->pluck('id')->all();
        $this->assertSame([$this->gold->id, $this->silver->id], $newest);
    }

    public function test_falls_back_to_database_matching_when_engine_is_down(): void
    {
        Http::fake(['ts.test:8108/*' => Http::response('down', 503)]);

        $ids = collect($this->getJson('/api/mobile/v1/products?q=watch&country=CI')->assertOk()->json('data'))->pluck('id')->all();

        $this->assertContains($this->gold->id, $ids);
        $this->assertContains($this->vibrator->id, $ids);
    }

    public function test_no_engine_match_means_no_results(): void
    {
        $this->engineFinds();

        $this->getJson('/api/mobile/v1/search?q=watch&country=CI')->assertOk()->assertJsonCount(0, 'data.products');
    }
}

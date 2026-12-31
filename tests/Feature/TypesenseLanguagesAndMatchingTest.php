<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Product;
use App\Models\ProductTranslation;
use App\Services\Search\TypesenseSearchService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class TypesenseLanguagesAndMatchingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['typesense' => [
            'enabled' => true, 'collection' => 'products', 'api_key' => 'k', 'connection_timeout_seconds' => 2,
            'nodes' => [['host' => 'ts.test', 'port' => 8108, 'protocol' => 'http']],
            'nearest_node' => ['host' => 'ts.test', 'port' => 8108, 'protocol' => 'http'],
        ]]);
    }

    private function fakeTypesense(int $found = 0): void
    {
        Http::fake([
            'ts.test:8108/collections/products/documents/search*' => Http::response(['found' => $found, 'hits' => []]),
            'ts.test:8108/collections/products/documents*' => Http::response(['ok' => true]),
            // An existing collection from before the language fields.
            'ts.test:8108/collections/products' => fn (Request $r) => $r->method() === 'GET'
                ? Http::response(['name' => 'products', 'fields' => [['name' => 'name'], ['name' => 'description']]])
                : Http::response(['ok' => true]),
        ]);
    }

    private function searches(): \Illuminate\Support\Collection
    {
        return collect(Http::recorded())->map(fn ($pair) => $pair[0])->filter(fn (Request $r) => str_contains($r->url(), '/documents/search'))->values();
    }

    public function test_index_gets_french_and_arabic_names_and_adult_flag(): void
    {
        $this->fakeTypesense();
        $product = Product::factory()->create(['name' => 'Wireless Remote Control Vibrator']);
        ProductTranslation::withoutEvents(function () use ($product) {
            ProductTranslation::create(['product_id' => $product->id, 'locale' => 'fr', 'name' => 'Vibromasseur sans fil']);
            ProductTranslation::create(['product_id' => $product->id, 'locale' => 'ar', 'name' => 'جهاز لاسلكي']);
        });
        Http::fake(); // keep earlier stubs, reset nothing
        $this->fakeTypesense();

        app(TypesenseSearchService::class)->upsert($product->fresh());

        Http::assertSent(fn (Request $r) => $r->method() === 'PATCH'
            && collect($r['fields'])->pluck('name')->all() === ['name_fr', 'name_ar', 'is_adult', 'description_ar', 'keywords_ar', 'available_ci', 'available_uae']);
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'action=upsert')
            && $r['name_fr'] === 'Vibromasseur sans fil' && $r['name_ar'] === 'جهاز لاسلكي' && $r['is_adult'] === true);
    }

    public function test_uae_shoppers_only_search_products_sold_in_the_uae(): void
    {
        $this->fakeTypesense(0);
        $this->app->instance('request', $request = \Illuminate\Http\Request::create('/search'));
        $service = app(TypesenseSearchService::class);

        foreach (['AE' => 'available_uae:=true', 'CI' => 'available_ci:!=false'] as $country => $filter) {
            $request->attributes->set(\App\Http\Middleware\ResolveStorefrontMarket::REQUEST_ATTRIBUTE, [
                'country' => $country, 'market' => \App\Support\StorefrontMarket::marketForCountry($country),
            ]);
            $service->search('فستان', 5, 1);
            $this->assertStringEndsWith($filter, $this->searches()->last()['filter_by']);
        }
    }

    public function test_every_word_must_match_and_adult_products_are_hidden(): void
    {
        $this->fakeTypesense(0);

        app(TypesenseSearchService::class)->search('wireles earbuds', 5, 1);

        $searches = $this->searches();
        $this->assertCount(1, $searches); // two words, no synonyms: no word-dropping retry
        $this->assertSame('0', (string) $searches[0]['drop_tokens_threshold']);
        $this->assertStringContainsString('is_adult:!=true', $searches[0]['filter_by']);
        $this->assertStringContainsString('name_fr,name_ar', $searches[0]['query_by']);
    }

    public function test_long_queries_may_drop_words_on_retry(): void
    {
        $this->fakeTypesense(0);

        app(TypesenseSearchService::class)->search('red running shoes women', 5, 1);

        $searches = $this->searches();
        $this->assertCount(2, $searches);
        $this->assertSame('1', (string) $searches[1]['drop_tokens_threshold']);
    }

    public function test_adult_products_show_when_asked_for_by_name(): void
    {
        $this->fakeTypesense(0);

        app(TypesenseSearchService::class)->search('vibrator', 5, 1);

        $this->assertSame('is_active:=true', $this->searches()[0]['filter_by']);
    }

    public function test_index_ranks_products_people_want_above_untouched_ones(): void
    {
        $this->fakeTypesense();
        $wanted = Product::factory()->create(['name' => 'Analog Watch Gold']);
        $untouched = Product::factory()->create(['name' => 'Analog Watch Silver']);
        \Illuminate\Support\Facades\DB::table('wishlist_items')->insert(['customer_id' => \App\Models\Customer::factory()->create()->id, 'product_id' => $wanted->id, 'created_at' => now(), 'updated_at' => now()]);

        app(TypesenseSearchService::class)->upsert($wanted->fresh());
        app(TypesenseSearchService::class)->upsert($untouched->fresh());

        $docs = collect(Http::recorded())->map(fn ($pair) => $pair[0])
            ->filter(fn (Request $r) => str_contains($r->url(), 'action=upsert'))->mapWithKeys(fn (Request $r) => [$r['id'] => $r['popularity']]);
        $this->assertSame(3.0, (float) $docs[(string) $wanted->id]);
        $this->assertSame(0.0, (float) $docs[(string) $untouched->id]);

        // One order here beats any number of supplier reviews.
        $service = app(TypesenseSearchService::class);
        $this->assertGreaterThan(
            $service->popularity($untouched, (object) ['ordered' => 0, 'carts' => 0, 'wishlists' => 0, 'reviews' => 100000]),
            $service->popularity($untouched, (object) ['ordered' => 1, 'carts' => 0, 'wishlists' => 0, 'reviews' => 0]),
        );
    }

    public function test_products_in_the_adult_wellness_category_are_flagged(): void
    {
        $this->assertTrue(app(TypesenseSearchService::class)->containsAdultTerm('Mushroom Mute Immediately Wireless Toy Adult Wellness'));
        $this->assertFalse(app(TypesenseSearchService::class)->containsAdultTerm('Simple Womens Wireless Bra Intimates'));
    }

    public function test_saving_a_translation_refreshes_the_search_entry(): void
    {
        $this->fakeTypesense();
        $product = Product::factory()->create(['name' => 'Red running shoes']);

        ProductTranslation::create(['product_id' => $product->id, 'locale' => 'ar', 'name' => 'حذاء جري أحمر']);

        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'action=upsert') && $r['name_ar'] === 'حذاء جري أحمر');
    }
}

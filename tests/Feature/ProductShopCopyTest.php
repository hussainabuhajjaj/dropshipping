<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Product;
use App\Models\ProductTranslation;
use App\Services\AI\DeepSeekClient;
use App\Services\AI\ProductTranslationService;
use App\Services\AI\TranslationProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ProductShopCopyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.deepseek' => ['key' => 'test-key', 'retry_times' => 0, 'rate_limit' => 1000]]);
        $this->app->bind(TranslationProvider::class, DeepSeekClient::class);
    }

    private function deepSeekReplies(array $json): void
    {
        Http::fake(['*' => Http::response(['choices' => [['message' => ['content' => json_encode($json, JSON_UNESCAPED_UNICODE)]]]])]);
    }

    private function product(): Product
    {
        $product = Product::factory()->create(['name' => 'Red running shoes', 'description' => 'Light mesh shoes, sizes 38-44.']);
        $product->variants()->delete();

        return $product;
    }

    public function test_arabic_copy_is_written_for_shoppers_and_saved(): void
    {
        $product = $this->product();
        $this->deepSeekReplies(['1' => 'حذاء جري أحمر خفيف', '2' => 'حذاء شبكي خفيف، مقاسات 38-44.']);

        app(ProductTranslationService::class)->translate($product, ['ar'], 'en');

        $this->assertSame('حذاء جري أحمر خفيف', ProductTranslation::where('product_id', $product->id)->where('locale', 'ar')->value('name'));
        Http::assertSent(function (Request $request) {
            $prompt = $request['messages'][1]['content'] ?? '';

            return str_contains($prompt, '1. [TITLE] "Red running shoes"')
                && str_contains($prompt, '2. [DESCRIPTION]')
                && str_contains($prompt, 'to Arabic')
                && str_contains($prompt, 'what shoppers type into a search box');
        });
    }

    public function test_english_reply_for_arabic_is_not_saved(): void
    {
        $product = $this->product();
        $this->deepSeekReplies(['1' => 'Red running shoes for men', '2' => 'Light mesh shoes in many sizes.']);

        app(ProductTranslationService::class)->translate($product, ['ar'], 'en');

        $this->assertFalse(ProductTranslation::where('product_id', $product->id)->where('locale', 'ar')->exists());
    }

    public function test_english_title_is_rewritten_for_shoppers(): void
    {
        $product = $this->product();
        $product->translations()->where('locale', 'en')->delete();
        $this->deepSeekReplies(['1' => 'Lightweight Red Running Shoes', '2' => 'Stay light on your feet. Mesh upper, sizes 38-44.']);

        app(ProductTranslationService::class)->translate($product, ['en'], 'en');

        $this->assertSame('Lightweight Red Running Shoes', ProductTranslation::where('product_id', $product->id)->where('locale', 'en')->value('name'));
        Http::assertSent(fn (Request $request) => str_contains($request['messages'][1]['content'] ?? '', 'Rewrite the following numbered English product texts'));
    }

    public function test_search_finds_products_by_arabic_name(): void
    {
        $product = Product::factory()->create(['name' => 'Red running shoes', 'is_active' => true, 'selling_price' => 50]);
        ProductTranslation::updateOrCreate(['product_id' => $product->id, 'locale' => 'ar'], ['name' => 'حذاء جري أحمر']);

        $names = collect($this->getJson('/search/suggest?q='.urlencode('حذاء'))->assertOk()->json('products'))->pluck('id')->all();

        $this->assertContains($product->id, $names);
    }
}

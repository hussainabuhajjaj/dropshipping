<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\TranslateProductJob;
use App\Models\Product;
use App\Models\ProductTranslation;
use App\Services\AI\DeepSeekClient;
use App\Services\AI\ProductTranslationService;
use App\Services\AI\TranslationOutOfCreditException;
use App\Services\AI\TranslationProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class DeepSeekOutOfCreditTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.deepseek' => ['key' => 'test-key', 'retry_times' => 0, 'rate_limit' => 1000]]);
        $this->app->bind(TranslationProvider::class, DeepSeekClient::class);
    }

    private function noBalance(): void
    {
        // DeepSeek's reply when the account balance is empty.
        Http::fake(['*' => Http::response(['error' => ['message' => 'Insufficient Balance', 'type' => 'unknown_error']], 402)]);
    }

    public function test_402_pauses_further_requests(): void
    {
        $this->noBalance();
        $client = new DeepSeekClient();

        foreach ([1, 2, 3] as $_) {
            try {
                $client->translate('Red shoes', 'en', 'fr');
                $this->fail('Expected TranslationOutOfCreditException');
            } catch (TranslationOutOfCreditException) {
            }
        }

        Http::assertSentCount(1);
        $this->assertTrue(Cache::has(DeepSeekClient::OUT_OF_CREDIT_KEY));
    }

    public function test_other_errors_do_not_pause(): void
    {
        Http::fake(['*' => Http::response(['error' => ['message' => 'bad request']], 400)]);

        try {
            (new DeepSeekClient())->translate('Red shoes', 'en', 'fr');
            $this->fail('Expected an exception');
        } catch (TranslationOutOfCreditException) {
            $this->fail('A 400 must not pause translations');
        } catch (RequestException|\RuntimeException) {
        }

        $this->assertFalse(Cache::has(DeepSeekClient::OUT_OF_CREDIT_KEY));
    }

    public function test_job_stops_quietly_and_saves_no_english_as_french(): void
    {
        $this->noBalance();
        $product = Product::factory()->create(['name' => 'Red shoes']);

        (new TranslateProductJob((int) $product->id, ['fr'], 'en'))->handle(app(ProductTranslationService::class));

        $this->assertSame('failed', $product->fresh()->translation_status);
        $this->assertFalse(ProductTranslation::where('product_id', $product->id)->where('locale', 'fr')->exists());
        Http::assertSentCount(1);
    }
}

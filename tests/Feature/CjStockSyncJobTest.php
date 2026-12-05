<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Infrastructure\Fulfillment\Clients\CJDropshippingClient;
use App\Jobs\SyncCjStockChunkJob;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\Api\ApiException;
use App\Services\Api\ApiResponse;
use App\Services\Cj\CjStockSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Mockery;
use Tests\TestCase;

class CjStockSyncJobTest extends TestCase
{
    use RefreshDatabase;

    private function product(string $pid = 'PID1'): Product
    {
        $product = Product::factory()->create(['cj_pid' => $pid, 'cj_sync_enabled' => true, 'is_active' => true]);
        ProductVariant::factory()->for($product)->create(['cj_vid' => $pid.'-V1', 'cj_stock' => 5, 'stock_on_hand' => 5, 'price' => 1000, 'cost_price' => 3]);
        ProductVariant::factory()->for($product)->create(['cj_vid' => $pid.'-V2', 'cj_stock' => 7, 'stock_on_hand' => 7]);

        return $product;
    }

    private function inventory(string $pid, int $qty): ApiResponse
    {
        // Real CJ shape: the payload sits inside CJ's own envelope (verified against production).
        return new ApiResponse(true, 200, '', ['success' => true, 'code' => 200, 'data' => ['variantInventories' => [
            ['vid' => $pid.'-V1', 'inventory' => [['countryCode' => 'CN', 'totalInventory' => $qty], ['countryCode' => 'US', 'totalInventory' => 30]]],
        ]]], null);
    }

    private function fakeCj(callable $inventory): void
    {
        $client = Mockery::mock(CJDropshippingClient::class);
        $client->shouldReceive('getInventoryByPid')->andReturnUsing($inventory);
        $this->app->instance(CJDropshippingClient::class, $client);
    }

    public function test_refreshes_stock_without_touching_prices(): void
    {
        $product = $this->product();
        $this->fakeCj(fn () => $this->inventory('PID1', 120));

        $this->assertSame(CjStockSyncService::SYNCED, app(CjStockSyncService::class)->sync('PID1'));

        $v1 = ProductVariant::where('cj_vid', 'PID1-V1')->first();
        $this->assertSame(150, (int) $v1->cj_stock);
        $this->assertSame(150, (int) $v1->stock_on_hand);
        $this->assertSame(1000.0, (float) $v1->price);
        $this->assertSame(3.0, (float) $v1->cost_price);
        $this->assertSame(0, (int) ProductVariant::where('cj_vid', 'PID1-V2')->value('stock_on_hand')); // no longer listed by CJ
        $this->assertNotNull($product->fresh()->cj_stock_synced_at);
        $this->assertSame(150, (int) $product->fresh()->cj_total_stock);
    }

    public function test_product_removed_from_cj_is_hidden(): void
    {
        $product = $this->product();
        $this->fakeCj(fn () => throw new ApiException('Product has been removed from shelves, pid:PID1', 200, '1602002'));

        $this->assertSame(CjStockSyncService::REMOVED, app(CjStockSyncService::class)->sync('PID1'));

        $product->refresh();
        $this->assertFalse((bool) $product->is_active);
        $this->assertFalse((bool) $product->cj_sync_enabled);
        $this->assertNotNull($product->cj_removed_from_shelves_at);
    }

    public function test_empty_answer_keeps_last_known_stock(): void
    {
        $product = $this->product();
        $this->fakeCj(fn () => new ApiResponse(true, 200, '', ['success' => true, 'data' => ['variantInventories' => []]], null));

        $this->assertSame(CjStockSyncService::EMPTY, app(CjStockSyncService::class)->sync('PID1'));
        $this->assertSame(5, (int) ProductVariant::where('cj_vid', 'PID1-V1')->value('stock_on_hand'));
        $this->assertNotNull($product->fresh()->cj_stock_synced_at); // checked, so the sweep moves on
    }

    public function test_unexpected_shape_does_not_mark_the_product_checked(): void
    {
        $product = $this->product();
        $this->fakeCj(fn () => new ApiResponse(true, 200, '', ['success' => true, 'data' => ['somethingElse' => []]], null));

        try {
            app(CjStockSyncService::class)->sync('PID1');
            $this->fail('Expected an ApiException');
        } catch (ApiException) {
        }

        $this->assertNull($product->fresh()->cj_stock_synced_at);
    }

    public function test_chunk_retries_once_on_rate_limit_and_continues_after_errors(): void
    {
        config(['services.cj.stock_sync_qps' => 1000]); // no real pacing in tests
        $this->product('A');
        $this->product('B');
        $calls = [];
        $this->fakeCj(function (string $pid) use (&$calls) {
            $calls[] = $pid;
            if ($pid === 'A' && count($calls) === 1) {
                throw new ApiException('Too Many Requests, QPS limit is 1 time/1second', 429);
            }
            if ($pid === 'B') {
                throw new ApiException('Unexpected CJ error', 500);
            }

            return $this->inventory($pid, 9);
        });

        (new SyncCjStockChunkJob(['A', 'B']))->handle(app(CjStockSyncService::class));

        $this->assertSame(['A', 'A', 'B'], $calls);
        $this->assertSame(39, (int) ProductVariant::where('cj_vid', 'A-V1')->value('stock_on_hand'));
        $this->assertSame(5, (int) ProductVariant::where('cj_vid', 'B-V1')->value('stock_on_hand'));
    }

    public function test_command_queues_stalest_products_in_chunks(): void
    {
        Queue::fake();
        Product::factory()->create(['cj_pid' => 'FRESH', 'cj_sync_enabled' => true, 'cj_stock_synced_at' => now()]);
        Product::factory()->create(['cj_pid' => 'OLD', 'cj_sync_enabled' => true, 'cj_stock_synced_at' => now()->subDays(3)]);
        Product::factory()->create(['cj_pid' => 'NEVER', 'cj_sync_enabled' => true, 'cj_stock_synced_at' => null]);

        $this->artisan('cj:sync-variants --limit=1')->assertSuccessful();
        Queue::assertPushed(SyncCjStockChunkJob::class, fn ($job) => $job->pids === ['NEVER']);
    }

    public function test_command_skips_while_a_batch_is_still_running(): void
    {
        Queue::fake();
        Product::factory()->create(['cj_pid' => 'OLD', 'cj_sync_enabled' => true, 'cj_stock_synced_at' => null]);
        SyncCjStockChunkJob::dispatch(['RUNNING']);

        $this->artisan('cj:sync-variants')->assertSuccessful();
        Queue::assertPushed(SyncCjStockChunkJob::class, 1);
    }
}

<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Products\Models\Product;
use App\Jobs\SyncCjStockChunkJob;
use App\Jobs\SyncCjVariantsJobImproved;
use App\Services\Cj\CjStockSyncService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;

class SyncCjVariants extends Command
{
    protected $signature = 'cj:sync-variants {--product-id= : Sync a specific product ID (optional)} {--limit=480 : Products per batch, products in carts or orders first, then stalest stock (480 = ~10 min at 0.8 calls/s)} {--stale-hours=6 : Skip products whose stock was synced more recently}';

    protected $description = 'Sync variants and stock levels from CJ Dropshipping API for products';

    public function handle(): int
    {
        $productId = $this->option('product-id');

        if ($productId) {
            // Sync single product
            $product = Product::where('cj_pid', $productId)->orWhere('id', $productId)->first();

            if (!$product || !$product->cj_pid) {
                $this->error("Product not found or has no CJ PID: {$productId}");
                return self::FAILURE;
            }

            $this->info("Syncing variants for product: {$product->name} (CJ PID: {$product->cj_pid})");
            SyncCjVariantsJobImproved::dispatch($product->cj_pid);
            $this->info('Dispatch queued successfully.');

            return self::SUCCESS;
        }

        // One sweep batch at a time: the cj-stock queue has a single paced worker.
        if (Queue::size('cj-stock') > 0) {
            $this->info('Previous CJ stock batch still running; skipping.');
            return self::SUCCESS;
        }

        // Each stock check costs 10 of CJ's daily API points; keep the reserve for checkout quotes, imports and orders.
        if (CjStockSyncService::pointsBelowReserve()) {
            $this->info('CJ API points are at the reserve; skipping until they refill.');
            return self::SUCCESS;
        }

        $limit = max(1, (int) $this->option('limit'));
        $stale = fn () => Product::whereNotNull('cj_pid')
            ->where('cj_sync_enabled', true)
            ->where(fn ($q) => $q->whereNull('cj_stock_synced_at')
                ->orWhere('cj_stock_synced_at', '<', now()->subHours(max(0, (int) $this->option('stale-hours')))))
            ->orderBy('cj_stock_synced_at');

        // Points cover only a few thousand checks a day, so products shoppers are buying go first:
        // in a cart in the last 14 days or ordered in the last 30.
        $popular = $stale()
            ->where(fn ($q) => $q
                ->whereIn('id', DB::table('cart_items')->where('updated_at', '>', now()->subDays(14))->select('product_id'))
                ->orWhereIn('id', DB::table('order_items')
                    ->join('product_variants', 'product_variants.id', '=', 'order_items.product_variant_id')
                    ->where('order_items.created_at', '>', now()->subDays(30))
                    ->select('product_variants.product_id')))
            ->limit($limit)
            ->pluck('cj_pid');

        $pids = $popular->count() >= $limit
            ? $popular
            : $popular->concat($stale()->whereNotIn('cj_pid', $popular)->limit($limit - $popular->count())->pluck('cj_pid'));

        $pids->chunk(50)->each(fn ($chunk) => SyncCjStockChunkJob::dispatch($chunk->values()->all()));

        $this->info("Queued {$pids->count()} CJ products for a stock sync.");
        Log::info('CJ stock sweep batch queued', ['product_count' => $pids->count(), 'shopper_products' => $popular->count()]);

        return self::SUCCESS;
    }
}

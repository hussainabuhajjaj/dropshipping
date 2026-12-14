<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Services\Api\ApiException;
use App\Services\Cj\CjStockSyncService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Syncs CJ stock for a chunk of products, one CJ call at a time.
 * Runs on the "cj-stock" queue, which has exactly one Horizon worker, so pacing here
 * is the only thing between this sweep and CJ's account-wide QPS limit.
 */
class SyncCjStockChunkJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 1;

    public int $timeout = 600;

    /** @param list<string> $pids */
    public function __construct(public array $pids)
    {
        $this->onQueue('cj-stock');
    }

    public function handle(CjStockSyncService $sync): void
    {
        // Leave part of CJ's per-account QPS for cart/checkout stock checks and freight quotes.
        $gapUs = (int) (1_000_000 / max(0.1, (float) config('services.cj.stock_sync_qps', 0.8)));
        $counts = [];
        $last = 0.0;

        foreach ($this->pids as $i => $pid) {
            // Stop at the reserve: the rest stays stale and the next sweep picks it up when points refill.
            if (CjStockSyncService::pointsBelowReserve()) {
                $counts['deferred_for_points'] = count($this->pids) - $i;
                break;
            }

            foreach ([1, 2] as $attempt) {
                usleep(max(0, (int) ($gapUs - (microtime(true) - $last) * 1_000_000)));
                $last = microtime(true);

                try {
                    $status = $sync->sync($pid);
                } catch (ApiException $e) {
                    if (CjStockSyncService::isOutOfPoints($e)) {
                        $status = 'out_of_points'; // the service recorded a zero balance, so the next product stops the chunk
                    } elseif ($attempt === 1 && CjStockSyncService::isRateLimited($e)) {
                        usleep(2_000_000); // another CJ caller took the slot; back off once

                        continue;
                    } else {
                        $status = 'error';
                        Log::warning('CJ stock sync failed', ['cj_pid' => $pid, 'error' => $e->getMessage()]);
                    }
                } catch (Throwable $e) {
                    $status = 'error';
                    Log::error('CJ stock sync crashed', ['cj_pid' => $pid, 'error' => $e->getMessage()]);
                }

                $counts[$status] = ($counts[$status] ?? 0) + 1;
                break;
            }
        }

        Log::info('CJ stock chunk done', $counts + ['products' => count($this->pids)]);
    }
}

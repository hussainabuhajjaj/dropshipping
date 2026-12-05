<?php

declare(strict_types=1);

namespace App\Services\Cj;

use App\Domain\Products\Models\Product;
use App\Infrastructure\Fulfillment\Clients\CJDropshippingClient;
use App\Services\Api\ApiException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Refreshes one CJ product's variant stock with a single getInventoryByPid call and
 * hides products CJ has taken off sale. Never touches cost or price (the pricing engine owns those).
 */
class CjStockSyncService
{
    public const SYNCED = 'synced';

    public const REMOVED = 'removed';

    public const EMPTY = 'empty';

    public const MISSING = 'missing';

    public function __construct(private readonly CJDropshippingClient $client) {}

    /**
     * @throws ApiException for anything other than "removed from shelves" (callers decide on retry)
     */
    public function sync(string $pid): string
    {
        $product = Product::where('cj_pid', $pid)->first();
        if (! $product) {
            return self::MISSING;
        }

        try {
            $data = $this->client->getInventoryByPid($pid)->data ?? [];
        } catch (ApiException $e) {
            if (! self::isRemovedFromShelves($e)) {
                throw $e;
            }

            Product::where('cj_pid', $pid)->update([
                'status' => 'draft',
                'is_active' => false,
                'cj_sync_enabled' => false,
                'cj_synced_at' => now(),
                'cj_stock_synced_at' => now(),
                'cj_removed_from_shelves_at' => now(),
                'cj_removed_reason' => substr($e->getMessage(), 0, 500),
            ]);
            Log::warning('CJ product removed from shelves; hidden', ['cj_pid' => $pid]);

            return self::REMOVED;
        }

        // CJ wraps this endpoint's payload in its own envelope: {success, code, data: {variantInventories: [...]}}.
        if (is_array($data['data'] ?? null)) {
            $data = $data['data'];
        }
        // An unexpected shape must not mark the product as checked.
        if (! is_array($data) || ! array_key_exists('variantInventories', $data)) {
            throw new ApiException('Unexpected CJ inventory response shape for pid '.$pid);
        }

        $stockByVid = [];
        foreach ((array) $data['variantInventories'] as $row) {
            $vid = (string) ($row['vid'] ?? '');
            if ($vid !== '') {
                $stockByVid[$vid] = array_sum(array_map(fn ($i) => (int) ($i['totalInventory'] ?? 0), (array) ($row['inventory'] ?? [])));
            }
        }

        // An empty answer is not proof the stock is gone: keep the last known stock, but mark it checked.
        if ($stockByVid === []) {
            $product->forceFill(['cj_stock_synced_at' => now()])->save();

            return self::EMPTY;
        }

        DB::transaction(function () use ($product, $stockByVid) {
            foreach ($product->variants()->whereNotNull('cj_vid')->get() as $variant) {
                $qty = $stockByVid[$variant->cj_vid] ?? 0; // variant no longer listed by CJ: not sellable
                $variant->update(['cj_stock' => $qty, 'stock_on_hand' => $qty, 'cj_stock_synced_at' => now()]);
            }

            $product->update([
                'cj_total_stock' => array_sum($stockByVid),
                'cj_synced_at' => now(),
                'cj_stock_synced_at' => now(),
                'cj_removed_from_shelves_at' => null,
                'cj_removed_reason' => null,
            ]);
        });

        return self::SYNCED;
    }

    public static function isRemovedFromShelves(ApiException $e): bool
    {
        $message = strtolower($e->getMessage());

        return str_contains($message, 'removed from shelves')
            || str_contains($message, 'off shelf')
            || in_array($e->codeString, ['PRODUCT_OFF_SHELF', '1602002'], true);
    }

    public static function isRateLimited(ApiException $e): bool
    {
        return $e->status === 429 || str_contains(strtolower($e->getMessage()), 'too many requests');
    }
}

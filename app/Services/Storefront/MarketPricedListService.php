<?php

declare(strict_types=1);

namespace App\Services\Storefront;

use App\Domain\Products\Models\Product;
use App\Services\Currency\MarketMoneyService;
use App\Services\Pricing\MarketPriceContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;

/**
 * Paginate a bounded candidate query by the canonical runtime MARKET price so
 * that UAE filtering and price sorting use the SAME price the storefront
 * displays (MarketPriceContext::displayVariantAndPrice() -> MarketMoneyService).
 *
 * CI is intentionally NOT routed through here: it keeps its existing SQL
 * selling_price / variant.price filter and sort byte-for-byte.
 *
 * The caller must apply all market-independent predicates first (category,
 * search, rating, in_stock, brand, attributes, ...). This service only adds
 * the runtime-price pass:
 *
 *     bounded query -> chunk -> resolve display price -> filter -> sort
 *                   -> correct LengthAwarePaginator
 *
 * Prices are compared in the current MARKET currency (AED for UAE), never USD
 * vs AED. Unavailable (uncomputable) prices are excluded from min/max filtering
 * and placed last in price sorts.
 */
class MarketPricedListService
{
    public function __construct(
        private readonly MarketPriceContext $marketContext,
        private readonly MarketMoneyService $money,
    ) {
    }

    /**
     * @param  Builder  $query  bounded Product query (relations already eager-loaded)
     * @param  float|null  $min  min price in the current market currency
     * @param  float|null  $max  max price in the current market currency
     * @param  string|null  $sort  'price_asc' | 'price_desc' | any non-price sort
     */
    public function paginate(
        Builder $query,
        ?float $min,
        ?float $max,
        ?string $sort,
        int $perPage,
        ?int $page = null,
    ): LengthAwarePaginator {
        $page = max(1, $page ?? LengthAwarePaginator::resolveCurrentPage());
        $offset = max(0, ($page - 1) * $perPage);
        $priceSort = $sort === 'price_asc' || $sort === 'price_desc';
        $descending = $sort === 'price_desc';
        $hasPriceFilter = $min !== null || $max !== null;
        $market = $this->marketContext->market();

        // Work on a clone so we never mutate the caller's query (chunking sets
        // offset/limit on the builder it runs against).
        $query = clone $query;

        // Deterministic chunking: append the primary key as a stable tiebreaker
        // so offset/limit chunking never skips or duplicates rows.
        $query->orderBy($query->getModel()->getQualifiedKeyName(), 'asc');

        $total = 0;
        $pageItems = collect();
        $topCandidates = collect();

        $query->chunk(250, function ($batch) use (
            &$total,
            &$pageItems,
            &$topCandidates,
            $min,
            $max,
            $offset,
            $perPage,
            $priceSort,
            $descending,
            $hasPriceFilter,
            $market,
            $page,
        ): void {
            $priced = $batch
                ->map(fn (Product $product): array => $this->priceEntry($product, $market))
                ->filter(fn (array $entry): bool => $this->passesPriceFilter($entry, $min, $max, $hasPriceFilter))
                ->values();

            $total += $priced->count();

            if ($priceSort) {
                $topCandidates = $topCandidates
                    ->concat($priced)
                    ->sortBy(fn (array $entry): float => $this->sortKey($entry, $descending), SORT_REGULAR, $descending)
                    ->take($page * $perPage)
                    ->values();

                return;
            }

            // Filter-only (no price sort): preserve the query's own order and
            // stream only the requested page window.
            $batchStart = $total - $priced->count();
            $sliceStart = max(0, $offset - $batchStart);
            $sliceEnd = min($priced->count(), $offset + $perPage - $batchStart);
            if ($sliceEnd > $sliceStart) {
                $pageItems = $pageItems->concat($priced->slice($sliceStart, $sliceEnd - $sliceStart));
            }
        });

        if ($priceSort) {
            $pageItems = $topCandidates->slice($offset, $perPage)->values();
        }

        $items = $pageItems->map(fn (array $entry): Product => $entry[0])->values();

        return new LengthAwarePaginator(
            $items,
            $total,
            $perPage,
            $page,
            [
                'path' => LengthAwarePaginator::resolveCurrentPath(),
                'query' => request()->query(),
            ],
        );
    }

    /**
     * Paginate an already-fetched product collection by the canonical runtime
     * market price. Used by small already-in-memory candidate sets (e.g. the
     * hybrid collection path) where a Builder-level chunked pass is unnecessary.
     *
     * Non-price sorts preserve the caller's input order; price_asc/price_desc
     * sort by runtime price with unavailable products last.
     */
    public function paginateCollection(Collection $products, ?float $min, ?float $max, ?string $sort, int $perPage, int $page): LengthAwarePaginator
    {
        $page = max(1, $page);
        $offset = max(0, ($page - 1) * $perPage);
        $priceSort = $sort === 'price_asc' || $sort === 'price_desc';
        $descending = $sort === 'price_desc';
        $hasPriceFilter = $min !== null || $max !== null;
        $market = $this->marketContext->market();

        $entries = $products->map(fn (Product $product): array => $this->priceEntry($product, $market));

        if ($hasPriceFilter) {
            $entries = $entries->filter(fn (array $entry): bool => $this->passesPriceFilter($entry, $min, $max, true))->values();
        }

        if ($priceSort) {
            $entries = $entries->sortBy(fn (array $entry): float => $this->sortKey($entry, $descending), SORT_REGULAR, $descending)->values();
        }

        $total = $entries->count();
        $items = $entries->slice($offset, $perPage)->map(fn (array $entry): Product => $entry[0])->values();

        return new LengthAwarePaginator(
            $items,
            $total,
            $perPage,
            $page,
            [
                'path' => LengthAwarePaginator::resolveCurrentPath(),
                'query' => request()->query(),
            ],
        );
    }

    /** @return array{min:?float,max:?float} */
    public function priceRange(Builder $query): array
    {
        $range = ['min' => null, 'max' => null];
        $market = $this->marketContext->market();
        if ($market === null) {
            return $range;
        }

        $query = clone $query;
        $query->setEagerLoads([])->reorder()->orderBy($query->getModel()->getQualifiedKeyName());

        $query->chunk(250, function (Collection $products) use (&$range): void {
            $products->load('variants');

            foreach ($products as $product) {
                $entry = $this->priceEntry($product, $market);
                if ($entry[2] || ! is_numeric($entry[1])) {
                    continue;
                }

                $price = (float) $entry[1];
                $range['min'] = $range['min'] === null ? $price : min($range['min'], $price);
                $range['max'] = $range['max'] === null ? $price : max($range['max'], $price);
            }
        });

        return [
            'min' => $range['min'] !== null ? round($range['min'], 2) : null,
            'max' => $range['max'] !== null ? round($range['max'], 2) : null,
        ];
    }

    /**
     * @return array{0: Product, 1: float|null, 2: bool} [product, marketPrice, unavailable]
     */
    private function priceEntry(Product $product, string $market): array
    {
        $display = $this->marketContext->displayVariantAndPrice($product);
        $usd = $display['price'];
        $unavailable = $display['price_unavailable'] || $usd === null;

        $price = $unavailable
            ? null
            : $this->money->tryConvertFromUsd((float) $usd, $market);
        $unavailable = $unavailable || $price === null;

        return [$product, $price, $unavailable];
    }

    private function passesPriceFilter(array $entry, ?float $min, ?float $max, bool $hasPriceFilter): bool
    {
        if ($hasPriceFilter && $entry[2]) {
            return false; // unavailable products are excluded when price filtering
        }

        $price = (float) $entry[1];

        return ($min === null || $price >= $min) && ($max === null || $price <= $max);
    }

    private function sortKey(array $entry, bool $descending): float
    {
        if ($entry[2]) {
            return $descending ? -PHP_FLOAT_MAX : PHP_FLOAT_MAX;
        }

        return (float) $entry[1];
    }
}

<?php

namespace App\Services\Search;

use App\Models\Product;
use App\Support\SearchText;
use App\Support\StorefrontMarket;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

class TypesenseSearchService
{
    /** Translated names (French and Arabic shoppers search in their language) and the adult flag. */
    private const ADDED_FIELDS = [
        ['name' => 'name_fr', 'type' => 'string', 'optional' => true, 'locale' => 'fr'],
        ['name' => 'name_ar', 'type' => 'string', 'optional' => true, 'locale' => 'ar'],
        ['name' => 'is_adult', 'type' => 'bool', 'optional' => true, 'facet' => true],
        ['name' => 'description_ar', 'type' => 'string', 'optional' => true, 'locale' => 'ar'],
        ['name' => 'keywords_ar', 'type' => 'string[]', 'optional' => true, 'locale' => 'ar'],
        ['name' => 'available_ci', 'type' => 'bool', 'optional' => true, 'facet' => true],
        ['name' => 'available_uae', 'type' => 'bool', 'optional' => true, 'facet' => true],
    ];

    /** Words in a product or category name, or a search, that mark it adult-only (English and French). */
    private const ADULT_TERMS = [
        'adult wellness', // the CJ category holding most adult products, often under harmless-sounding names
        'vibrator', 'dildo', 'sex toy', 'sextoy', 'sex doll', 'masturbat', 'prostate massager', 'breast clip',
        'nipple clamp', 'bdsm', 'erotic', 'butt plug', 'anal plug', 'penis', 'g-spot',
        'vibromasseur', 'godemich', 'jouet sexuel', 'poupée sexuelle', 'érotique',
    ];

    /**
     * Primary search entrypoint.
     */
    public function search(string $query, int $perPage, int $page): LengthAwarePaginator
    {
        $response = $this->matches($query, $perPage, $page);

        $hits = $response->json('hits', []);
        $total = (int) ($response->json('found') ?? 0);
        $productIds = collect($hits)
            ->map(fn ($hit) => Arr::get($hit, 'document.id'))
            ->filter()
            ->values()
            ->all();

        if (empty($productIds)) {
            return new LengthAwarePaginator([], $total, $perPage, $page, [
                'path' => request()->url(),
                'query' => request()->query(),
            ]);
        }

        $products = Product::query()
            ->whereIn('id', $productIds)
            ->with(['images', 'category', 'variants', 'translations'])
            ->withAvg('reviews', 'rating')
            ->withCount('reviews')
            ->orderByRaw('FIELD(id, ' . implode(',', array_map('intval', $productIds)) . ')')
            ->get();

        return new LengthAwarePaginator(
            $products,
            $total,
            $perPage,
            $page,
            ['path' => request()->url(), 'query' => request()->query()]
        );
    }

    /**
     * IDs of the products matching $query, best first, for callers that filter, sort and page them
     * in the database (the mobile API). Null when Typesense is off or failing: keep your own matching.
     *
     * shortcut: only the best 250 matches (Typesense's page limit); page through hits if shoppers need more.
     *
     * @return list<int>|null
     */
    public function rankedIds(string $query, int $limit = 250): ?array
    {
        if (! config('typesense.enabled')) {
            return null;
        }

        try {
            return collect($this->matches($query, $limit, 1)->json('hits', []))
                ->map(fn ($hit) => (int) Arr::get($hit, 'document.id'))
                ->filter()
                ->values()
                ->all();
        } catch (\Throwable $e) {
            report($e);

            return null;
        }
    }

    /** Orders a product query like $rankedIds (best match first); works on MySQL and SQLite. */
    public static function orderByRank(\Illuminate\Database\Eloquent\Builder $products, array $rankedIds): \Illuminate\Database\Eloquent\Builder
    {
        if ($rankedIds === []) {
            return $products;
        }
        $cases = collect(array_values($rankedIds))->map(fn ($id, $rank) => 'WHEN ' . (int) $id . ' THEN ' . $rank)->implode(' ');

        return $products->orderByRaw('CASE ' . $products->qualifyColumn('id') . ' ' . $cases . ' ELSE ' . count($rankedIds) . ' END');
    }

    private function matches(string $query, int $perPage, int $page): \Illuminate\Http\Client\Response
    {
        $config = config('typesense');
        $node = $config['nearest_node'] ?? $config['nodes'][0];

        $endpoint = sprintf('%s://%s:%s/collections/%s/documents/search',
            $node['protocol'],
            $node['host'],
            $node['port'],
            $config['collection']
        );

        // Adult products appear only when the shopper names them; everyday searches never show them.
        $params = [
            'query_by' => 'name,name_fr,name_ar,code,variants,tags,keywords,keywords_ar,category_name,description,description_ar',
            'query_by_weights' => '8,8,8,5,3,2,3,3,1,1,1',
            'filter_by' => 'is_active:=true' . ($this->containsAdultTerm($query) ? '' : ' && is_adult:!=true') . $this->marketFilter(),
            'per_page' => $perPage,
            'page' => $page,
            'highlight_fields' => 'name',
            'num_typos' => 2,
            'prioritize_exact_match' => true,
            'prioritize_token_position' => true,
            'text_match_type' => 'max_weight',
        ];

        // Every word must match (typos allowed): dropping words turned "wireless earbuds" into any wireless product.
        $response = $this->searchRequest($endpoint, $params + [
            'q' => $query,
            'sort_by' => '_text_match(buckets:10):desc,popularity:desc,created_at:desc',
            'drop_tokens_threshold' => 0,
        ]);

        // Nothing found: try known synonyms, and let long queries drop their least important words.
        $expandedQuery = $this->expandQueryWithSynonyms($query);
        $wordCount = count(preg_split('/\s+/', trim($query)) ?: []);
        if (($response->json('found') ?? 0) === 0 && ($expandedQuery !== $query || $wordCount >= 3)) {
            $response = $this->searchRequest($endpoint, $params + [
                'q' => $expandedQuery,
                'sort_by' => '_text_match(buckets:10):desc,popularity:desc,created_at:desc',
                'drop_tokens_threshold' => 1,
            ]);
        }

        if ($response->failed()) {
            throw new \RuntimeException('Typesense search failed: ' . $response->body());
        }

        return $response;
    }

    /** Only products sold in the shopper's country; otherwise the other country's products fill the result page. */
    private function marketFilter(): string
    {
        return match (StorefrontMarket::contextMarket()) {
            StorefrontMarket::UAE => ' && available_uae:=true',
            StorefrontMarket::CI => ' && available_ci:!=false', // entries indexed before this field count as available
            default => '',
        };
    }

    private function searchRequest(string $endpoint, array $params): \Illuminate\Http\Client\Response
    {
        $config = config('typesense');

        return Http::withHeaders([
                'X-TYPESENSE-API-KEY' => $config['api_key'],
                'Content-Type' => 'application/json',
            ])
            ->timeout($config['connection_timeout_seconds'] ?? 2)
            ->get($endpoint, $params);
    }

    public function containsAdultTerm(string $text): bool
    {
        $text = mb_strtolower($text);
        foreach (self::ADULT_TERMS as $term) {
            if (str_contains($text, $term)) {
                return true;
            }
        }

        return false;
    }

    public function upsert(Product $product): void
    {
        $this->ensureCollection();

        $signals = $this->salesSignals((int) $product->id);
        $arabic = $product->translationForLocale('ar');
        $arabicKeywords = array_values(array_filter((array) ($product->seo_metadata['keywords_ar'] ?? []), 'is_string'));

        $doc = [
            'id' => (string) $product->id,
            'name' => (string) $product->name,
            'name_fr' => (string) ($product->translationForLocale('fr')?->name ?? ''),
            'name_ar' => (string) ($arabic?->name ?? ''),
            'description_ar' => strip_tags(str_replace('<', ' <', (string) ($arabic?->description ?? ''))),
            // Plus the spellings shoppers type: احمر for أحمر, شنطه for شنطة.
            'keywords_ar' => $arabic ? [...$arabicKeywords, SearchText::normalize($arabic->name . ' ' . implode(' ', $arabicKeywords))] : [],
            'available_ci' => (bool) ($product->available_ci ?? true),
            'available_uae' => (bool) ($product->available_uae ?? false),
            'is_adult' => $this->containsAdultTerm($product->name . ' ' . optional($product->category)->name),
            'code' => (string) ($product->code ?? ''),
            'description' => (string) ($product->description ?? ''),
            'category_name' => (string) (optional($product->category)->name ?? ''),
            'category_id' => (string) (optional($product->category)->id ?? ''),
            'price' => (float) $product->price,
            'currency' => (string) ($product->currency ?? 'USD'),
            'rating' => (float) $signals->rating,
            'reviews_count' => (int) $signals->reviews,
            'is_active' => (bool) $product->is_active,
            'created_at' => $product->created_at?->getTimestamp() ?? time(),
            'variants' => $product->variants->pluck('title')->filter()->values()->all(),
            'tags' => $product->tags ?? [],
            'keywords' => $this->buildKeywords($product),
            'popularity' => $this->popularity($product, $signals),
        ];

        $resp = $this->client()->post($this->collectionPath('documents') . '?action=upsert', $doc);
        if (! $resp->successful()) {
            throw new \RuntimeException('Typesense upsert failed: ' . $resp->body());
        }
    }

    /** What shoppers did with the product: units ordered, cart adds, wishlist saves, CJ reviews. */
    private function salesSignals(int $productId): object
    {
        return DB::selectOne(
            'select
                (select coalesce(sum(oi.quantity), 0) from order_items oi
                    join product_variants pv on pv.id = oi.product_variant_id
                    join orders o on o.id = oi.order_id
                    where pv.product_id = ? and o.status <> ?) as ordered,
                (select count(*) from cart_items where product_id = ?) as carts,
                (select count(*) from wishlist_items where product_id = ?) as wishlists,
                (select count(*) from product_reviews where product_id = ?) as reviews,
                (select coalesce(avg(rating), 0) from product_reviews where product_id = ?) as rating',
            [$productId, 'cancelled', $productId, $productId, $productId, $productId]
        );
    }

    /**
     * Ranks products that match a search equally well. One order here outranks any review count; CJ reviews
     * (supplier popularity) are capped at 20 points so they can't outrank a product people buy here.
     */
    public function popularity(Product $product, object $signals): float
    {
        return 25 * (float) $signals->ordered
            + 5 * (float) $signals->carts
            + 3 * (float) $signals->wishlists
            + min(20.0, 5 * log(1 + (float) $signals->reviews))
            + ($product->is_featured ? 5 : 0);
    }

    public function recreateCollection(): void
    {
        $config = config('typesense');
        $collection = $config['collection'];
        $client = $this->client();

        $client->delete('/collections/' . $collection);
        $this->ensureCollection(true);
    }

    public function delete(int|string $id): void
    {
        if (! config('typesense.enabled')) {
            return;
        }

        $this->client()->delete($this->collectionPath('documents/' . urlencode((string) $id)), []);
    }

    private function ensureCollection(bool $force = false): void
    {
        static $ensured = false;
        if ($ensured && ! $force) {
            return;
        }

        $config = config('typesense');
        $collection = $config['collection'];

        $client = $this->client();

        if (! $force) {
            $exists = $client->get('/collections/' . $collection);
            if ($exists->ok()) {
                // Collections created before these fields existed get them added in place.
                $have = collect($exists->json('fields', []))->pluck('name');
                $missing = array_values(array_filter(self::ADDED_FIELDS, fn ($field) => ! $have->contains($field['name'])));
                if ($missing !== []) {
                    $client->patch('/collections/' . $collection, ['fields' => $missing])->throw();
                }
                $ensured = true;
                return;
            }
        }

        $schema = [
            'name' => $collection,
            'fields' => [
                ['name' => 'name', 'type' => 'string', 'infix' => true],
                ...self::ADDED_FIELDS,
                ['name' => 'code', 'type' => 'string', 'infix' => true, 'optional' => true],
                ['name' => 'description', 'type' => 'string', 'infix' => true, 'optional' => true],
                ['name' => 'variants', 'type' => 'string[]', 'infix' => true, 'optional' => true],
                ['name' => 'tags', 'type' => 'string[]', 'facet' => true, 'optional' => true, 'infix' => true],
                ['name' => 'keywords', 'type' => 'string[]', 'facet' => true, 'optional' => true, 'infix' => true],
                ['name' => 'category_name', 'type' => 'string', 'facet' => true, 'optional' => true],
                ['name' => 'category_id', 'type' => 'string', 'facet' => true, 'optional' => true],
                ['name' => 'price', 'type' => 'float', 'sort' => true],
                ['name' => 'currency', 'type' => 'string', 'facet' => true],
                ['name' => 'rating', 'type' => 'float', 'sort' => true],
                ['name' => 'reviews_count', 'type' => 'int32', 'sort' => true],
                ['name' => 'popularity', 'type' => 'float', 'sort' => true, 'optional' => true],
                ['name' => 'is_active', 'type' => 'bool', 'facet' => true],
                ['name' => 'created_at', 'type' => 'int64', 'sort' => true],
            ],
            'default_sorting_field' => 'created_at',
            'enable_nested_fields' => false,
        ];

        $resp = $client->post('/collections', $schema);
        if (! $resp->successful()) {
            throw new \RuntimeException('Failed to create Typesense collection: ' . $resp->body());
        }

        $ensured = true;
    }

    private function collectionPath(string $suffix): string
    {
        return '/collections/' . config('typesense.collection') . '/' . ltrim($suffix, '/');
    }

    private function client()
    {
        $config = config('typesense');
        $node = $config['nearest_node'] ?? $config['nodes'][0];

        $base = sprintf('%s://%s:%s', $node['protocol'], $node['host'], $node['port']);

        return Http::withHeaders([
                'X-TYPESENSE-API-KEY' => $config['api_key'],
                'Content-Type' => 'application/json',
            ])
            ->baseUrl($base)
            ->timeout($config['connection_timeout_seconds'] ?? 2)
            ->acceptJson();
    }

    private function expandQueryWithSynonyms(string $query): string
    {
        $synonyms = [
            'tshirt' => ['t-shirt', 'tee', 't shirt', 'tshirts', 'tees'],
            'sneaker' => ['sneakers', 'trainer', 'trainers', 'running shoes'],
            'shoe' => ['shoes', 'footwear'],
        ];

        $terms = preg_split('/\s+/', strtolower(trim($query))) ?: [];
        $expanded = $terms;

        foreach ($terms as $term) {
            foreach ($synonyms as $key => $alts) {
                if ($term === $key || in_array($term, $alts, true)) {
                    $expanded = array_merge($expanded, [$key], $alts);
                }
            }
        }

        $expanded = array_values(array_unique(array_filter($expanded)));
        if (empty($expanded)) {
            return $query;
        }

        return implode(' ', $expanded);
    }

    private function buildKeywords(Product $product): array
    {
        $keywords = [];

        // From category
        if ($product->category) {
            $keywords[] = strtolower((string) $product->category->name);
            $keywords = array_merge($keywords, preg_split('/[-\s]+/', strtolower((string) $product->category->slug ?? '')) ?: []);
        }

        // From name and tags
        $keywords = array_merge($keywords, preg_split('/[-\s]+/', strtolower((string) $product->name)) ?: []);
        if (is_array($product->tags)) {
            $keywords = array_merge($keywords, array_map('strtolower', $product->tags));
        }

        // Heuristic product type extraction from name
        $name = strtolower((string) $product->name);
        $typeHints = ['tshirt' => ['tshirt','t-shirt','tee'], 'shirt' => ['shirt','top'], 'shoe' => ['shoe','sneaker','trainer'], 'dress' => ['dress'], 'pant' => ['pant','pants','trouser'], 'bag' => ['bag','backpack']];
        foreach ($typeHints as $base => $alts) {
            foreach ($alts as $needle) {
                if (str_contains($name, $needle)) {
                    $keywords[] = $base;
                    $keywords = array_merge($keywords, $alts);
                    break 2;
                }
            }
        }

        // Brand / material (if present)
        if (! empty($product->brand)) {
            $keywords[] = strtolower((string) $product->brand);
        }
        if (is_array($product->attributes ?? null)) {
            $material = $product->attributes['material'] ?? null;
            if ($material) {
                $keywords = array_merge($keywords, preg_split('/[-\s]+/', strtolower((string) $material)) ?: []);
            }
        }

        return array_values(array_filter(array_unique($keywords)));
    }
}

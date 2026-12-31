<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Products\Models\Product;
use App\Domain\Products\Services\CjProductImportService;
use App\Models\CategoryTranslation;
use App\Models\HomePageSetting;
use App\Models\MarketSetting;
use App\Models\ProductTranslation;
use App\Models\StorefrontCollection;
use App\Support\StorefrontMarket;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Fills the UAE side of the store from one JSON file. Safe to run again.
 * Ivory Coast prices, texts and availability of existing products are never written.
 */
class LoadUaeStore extends Command
{
    protected $signature = 'uae:load {file : JSON with settings, categories, products, collections and home} {--limit=0 : Import at most this many new CJ products in this run}';

    protected $description = 'Load approved UAE prices, Arabic texts, collections and home page (does not open the UAE store)';

    public function handle(CjProductImportService $importer): int
    {
        $data = is_file($this->argument('file')) ? json_decode((string) file_get_contents($this->argument('file')), true) : null;
        if (! is_array($data)) {
            $this->error('File not found or not valid JSON.');

            return self::FAILURE;
        }

        MarketSetting::query()->where('market', StorefrontMarket::UAE)->first()?->update($data['settings'] ?? []);

        foreach ($data['categories'] ?? [] as $id => $name) {
            CategoryTranslation::query()->updateOrCreate(['category_id' => $id, 'locale' => 'ar'], ['name' => $name]);
        }

        // An import first saves the product as available everywhere, which would send it to WooCommerce.
        config(['woocommerce.enabled' => false]);

        $loaded = $imported = 0;
        $missing = [];
        $limit = (int) $this->option('limit');

        foreach ($data['products'] ?? [] as $row) {
            $product = $this->find($row);

            if (! $product && isset($row['pid']) && ($limit === 0 || $imported < $limit)) {
                try {
                    $product = $importer->importByPid($row['pid'], ['translate' => false, 'syncReviews' => false]);
                    // New products are for the UAE only until someone enables Ivory Coast.
                    $product?->fill(['available_ci' => false])->saveQuietly();
                    $imported++;
                } catch (\Throwable $e) {
                    report($e);
                }
            }

            if (! $product || ! $this->loadProduct($product, $row)) {
                $missing[] = $row['name_ar'];
                continue;
            }
            $loaded++;
        }

        foreach ($data['collections'] ?? [] as $row) {
            $ids = array_values(array_filter(array_map(fn (array $ref) => $this->find($ref)?->id, $row['products'])));
            $collection = StorefrontCollection::query()->updateOrCreate(
                ['slug' => $row['slug']],
                ['market' => StorefrontMarket::UAE, 'type' => 'collection', 'selection_mode' => 'manual', 'is_active' => true] + $row['fields'],
            );
            $collection->products()->sync(collect($ids)->mapWithKeys(fn (int $id, int $position) => [$id => ['position' => $position]])->all());
        }

        foreach ($data['home'] ?? [] as $locale => $fields) {
            HomePageSetting::query()->updateOrCreate(['market' => StorefrontMarket::UAE, 'locale' => $locale], $fields);
        }

        $this->info("Loaded {$loaded} products ({$imported} new from CJ).");
        foreach ($missing as $name) {
            $this->warn("Not loaded: {$name}");
        }

        return $missing === [] ? self::SUCCESS : self::FAILURE;
    }

    private function find(array $row): ?Product
    {
        return isset($row['id'])
            ? Product::query()->find($row['id'])
            : Product::query()->where('cj_pid', $row['pid'])->first();
    }

    /** An option without an approved price would sell at the product's price, so a missing option stops the product. */
    private function loadProduct(Product $product, array $row): bool
    {
        return DB::transaction(function () use ($product, $row): bool {
            $variants = $product->variants()->get();
            $prices = $row['options'] ?? [];
            $known = $variants->map(fn ($variant) => (string) ($variant->metadata['cj_vid'] ?? $variant->cj_vid))->all();
            if (array_diff(array_map('strval', array_keys($prices)), $known) !== []) {
                return false;
            }

            foreach ($variants as $variant) {
                $variant->update(['uae_price' => $prices[(string) ($variant->metadata['cj_vid'] ?? $variant->cj_vid)] ?? null]);
            }

            $fields = ['uae_price' => $row['price'], 'available_uae' => true];
            if (isset($row['name_en']) && ! $product->available_ci) {
                $fields += ['name' => $row['name_en'], 'description' => $row['description_en'], 'cj_lock_description' => true, 'category_id' => $row['category_id'] ?? $product->category_id, 'status' => 'active', 'is_active' => true];
            }
            // Quietly: switching a product on otherwise announces it to every customer, Ivory Coast included.
            $product->fill($fields)->saveQuietly();

            // After the product, because saving it also refreshes the product in search.
            ProductTranslation::query()->updateOrCreate(
                ['product_id' => $product->id, 'locale' => 'ar'],
                ['name' => $row['name_ar'], 'description' => $row['description_ar']],
            );
            $product->fill(['searchable_text' => $product->generateSearchableText()])->saveQuietly();

            return true;
        });
    }
}

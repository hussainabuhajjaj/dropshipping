<?php

declare(strict_types=1);

namespace App\Domain\Products\Models;

use App\Domain\Orders\Models\OrderItem;
use App\Domain\Fulfillment\Models\FulfillmentProvider;
use App\Domain\Products\Services\PricingService;
use App\Models\ProductMarginLog;
use App\Models\ProductTranslation;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;
use Illuminate\Database\Eloquent\Builder;

class Product extends Model
{
    use HasFactory;
    use SoftDeletes;

    protected $fillable = [
        'cj_pid',
        'cj_sync_enabled',
        'cj_warehouse_id',
        'cj_warehouse_name',
        'cj_synced_at',
        'cj_stock_synced_at',
        'cj_imported_at',
        'cj_import_batch_id',
        'cj_removed_from_shelves_at',
        'cj_removed_reason',
        'cj_last_payload',
        'cj_last_changed_fields',
        'cj_lock_price',
        'cj_lock_description',
        'cj_lock_images',
        'cj_lock_variants',
        'cj_video_urls',
        'stock_on_hand',
        'cj_total_stock',
        'code',
        'slug',
        'name',
        'category_id',
        'description',
        'meta_title',
        'meta_description',
        'selling_price',
        'cost_price',
        'local_warehouse_id',
        'pricing_meta',
        'status',
        'currency',
        'supplier_currency',
        'default_fulfillment_provider_id',
        'supplier_id',
        'supplier_type',
        'supplier_product_url',
        'shipping_estimate_days',
        'is_active',
        'is_featured',
        'source_url',
        'options',
        'attributes',
        'seo_metadata',
        'marketing_metadata',
        'translation_status',
        'translated_locales',
        'last_translation_at',
        'import_quality_status',
        'import_quality_issues',
        'import_quality_checked_at',
        'searchable_text',
        'available_ci',
        'available_uae',
        'uae_price',
    ];

    protected $casts = [
        'options' => 'array',
        'attributes' => 'array',
        'pricing_meta' => 'array',
        'is_active' => 'boolean',
        'is_featured' => 'boolean',
        'cj_sync_enabled' => 'boolean',
        'cj_synced_at' => 'datetime',
        'cj_imported_at' => 'datetime',
        'cj_removed_from_shelves_at' => 'datetime',
        'cj_last_payload' => 'array',
        'cj_last_changed_fields' => 'array',
        'cj_lock_price' => 'boolean',
        'cj_lock_description' => 'boolean',
        'cj_lock_images' => 'boolean',
        'cj_lock_variants' => 'boolean',
        'cj_video_urls' => 'array',
        'stock_on_hand' => 'integer',
        'cj_total_stock' => 'integer',
        'seo_metadata' => 'array',
        'marketing_metadata' => 'array',
        'translated_locales' => 'array',
        'last_translation_at' => 'datetime',
        'import_quality_issues' => 'array',
        'import_quality_checked_at' => 'datetime',
        'supplier_currency' => 'string',
        'supplier_type' => 'string',
        'available_ci' => 'boolean',
        'available_uae' => 'boolean',
    ];

    public const MARKET_SCOPE = 'market_availability';

    /** Mirrors the column defaults: new products are CI-only until enabled elsewhere. */
    protected $attributes = [
        'available_ci' => true,
        'available_uae' => false,
    ];

    protected static function bootMarketAvailability(): void
    {
        // Storefront and API requests only see products enabled for their
        // market; admin, queues and console are unaffected (contextMarket() null).
        static::addGlobalScope(self::MARKET_SCOPE, function (Builder $query): void {
            $market = \App\Support\StorefrontMarket::contextMarket();
            if ($market !== null) {
                $query->where($query->qualifyColumn(\App\Support\StorefrontMarket::availabilityColumn($market)), true);
            }
            // CI shows stored prices; a product with no positive price anywhere would list as free.
            if ($market === \App\Support\StorefrontMarket::CI) {
                $query->where(function (Builder $priced) use ($query): void {
                    $priced->where($query->qualifyColumn('selling_price'), '>', 0)
                        ->orWhereExists(fn ($variants) => $variants->selectRaw('1')
                            ->from('product_variants')
                            ->whereColumn('product_variants.product_id', $query->qualifyColumn('id'))
                            ->where('product_variants.price', '>', 0));
                });
            }
        });

        // Audit admin changes to market availability.
        static::updated(function (self $product): void {
            $changed = array_intersect_key($product->getChanges(), array_flip(['available_ci', 'available_uae']));
            if ($changed === [] || auth()->id() === null) {
                return;
            }

            \App\Models\UserActivityLog::create([
                'user_id' => auth()->id(),
                'action' => 'products.market_availability.updated',
                'description' => "Changed market availability of product #{$product->id}",
                'model_type' => static::class,
                'model_id' => $product->id,
                'properties' => $changed,
                'ip_address' => request()->ip(),
                'user_agent' => request()->userAgent(),
                'url' => request()->fullUrl(),
            ]);
        });
    }

    /**
     * Sort key matching the displayed price: the cheapest priced option,
     * else the product-level price (see MarketPriceContext::displayVariantAndPrice).
     */
    public static function displayPriceSortColumn(): \Illuminate\Contracts\Database\Query\Expression
    {
        return \Illuminate\Support\Facades\DB::raw(
            '(COALESCE((SELECT MIN(pv.price) FROM product_variants pv WHERE pv.product_id = products.id AND pv.price > 0), products.selling_price))'
        );
    }

    public function scopeAvailableInMarket(Builder $query, string $market): Builder
    {
        return $query->where($query->qualifyColumn(\App\Support\StorefrontMarket::availabilityColumn($market)), true);
    }

    public function isAvailableInMarket(?string $market): bool
    {
        return $market !== null
            && in_array($market, \App\Support\StorefrontMarket::all(), true)
            && (bool) $this->getAttribute(\App\Support\StorefrontMarket::availabilityColumn($market));
    }

    /** @return list<string> */
    public function availableMarkets(): array
    {
        return array_values(array_filter(
            \App\Support\StorefrontMarket::all(),
            fn (string $market): bool => $this->isAvailableInMarket($market)
        ));
    }

    public function variants(): HasMany
    {
        return $this->hasMany(ProductVariant::class);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    public function localWarehouse(): BelongsTo
    {
        return $this->belongsTo(\App\Models\LocalWareHouse::class, 'local_warehouse_id');
    }

    public function images(): HasMany
    {
        return $this->hasMany(ProductImage::class);
    }

    public function defaultFulfillmentProvider(): BelongsTo
    {
        return $this->belongsTo(FulfillmentProvider::class, 'default_fulfillment_provider_id');
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(FulfillmentProvider::class, 'supplier_id');
    }

    public function reviews(): HasMany
    {
        return $this->hasMany(\App\Models\ProductReview::class);
    }

    public function translations(): HasMany
    {
        return $this->hasMany(ProductTranslation::class);
    }

    public function orderItems(): HasManyThrough
    {
        return $this->hasManyThrough(
            OrderItem::class,
            ProductVariant::class,
            'product_id',
            'product_variant_id',
            'id',
            'id'
        );
    }

    public function marginLogs(): HasMany
    {
        return $this->hasMany(ProductMarginLog::class, 'product_id');
    }

    public function latestMarginLog(): HasOne
    {
        return $this->hasOne(ProductMarginLog::class, 'product_id')
            ->whereNull('variant_id')
            ->latestOfMany();
    }

    public function translationForLocale(?string $locale): ?ProductTranslation
    {
        if (! $locale) {
            return null;
        }

        if ($this->relationLoaded('translations')) {
            return $this->translations->firstWhere('locale', $locale);
        }

        return $this->translations()->where('locale', $locale)->first();
    }

    public function scopePriceRange(Builder $query, ?float $min, ?float $max): Builder
    {
        if ($min === null && $max === null) {
            return $query;
        }

        return $query->where(function (Builder $builder) use ($min, $max) {
            $builder->where(function (Builder $priceQuery) use ($min, $max) {
                if ($min !== null) {
                    $priceQuery->where('selling_price', '>=', $min);
                }
                if ($max !== null) {
                    $priceQuery->where('selling_price', '<=', $max);
                }
            });

            $builder->orWhereHas('variants', function (Builder $variantQuery) use ($min, $max) {
                if ($min !== null) {
                    $variantQuery->where('price', '>=', $min);
                }
                if ($max !== null) {
                    $variantQuery->where('price', '<=', $max);
                }
            });
        });
    }

    public function scopeWithQualityScore(Builder $query, int $staleHours = 24): Builder
    {
        $staleHours = max(1, $staleHours);
        $staleCutoff = now()->subHours($staleHours)->toDateTimeString();
        $marginFactor = (1 + ((float) config('pricing.min_margin_percent', 20) / 100))
            * (1 + ((float) config('pricing.shipping_buffer_percent', 10) / 100));
        $pricingPenaltySql = PricingService::usesNewEngine()
            ? '0'
            : <<<SQL
CASE
    WHEN products.cost_price IS NULL
        OR products.cost_price <= 0
        OR products.selling_price < (products.cost_price * ?)
        THEN 10
    ELSE 0
END
SQL;

        $sql = <<<SQL
GREATEST(
    0,
    LEAST(
        100,
        (
            100
            - CASE
                WHEN products.selling_price IS NULL OR products.selling_price <= 0
                    THEN 35
                ELSE 0
            END
            - CASE
                WHEN EXISTS (
                    SELECT 1
                    FROM product_variants pv
                    WHERE pv.product_id = products.id
                        AND (pv.price IS NULL OR pv.price <= 0)
                ) THEN 20
                ELSE 0
            END
            - CASE
                WHEN NOT EXISTS (
                    SELECT 1
                    FROM product_images pi
                    WHERE pi.product_id = products.id
                ) THEN 10
                ELSE 0
            END
            - CASE
                WHEN products.translation_status IS NULL
                    OR products.translation_status = 'not translated'
                    OR NOT EXISTS (
                        SELECT 1
                        FROM product_translations pt
                        WHERE pt.product_id = products.id
                    ) THEN 15
                ELSE 0
            END
            - {$pricingPenaltySql}
            - CASE
                WHEN products.cj_pid IS NOT NULL
                    AND products.cj_sync_enabled = 1
                    AND (products.cj_synced_at IS NULL OR products.cj_synced_at < ?)
                    THEN 10
                ELSE 0
            END
        )
    )
) AS quality_score
SQL;

        if (empty($query->getQuery()->columns)) {
            $query->select('products.*');
        }

        $bindings = PricingService::usesNewEngine()
            ? [$staleCutoff]
            : [$marginFactor, $staleCutoff];

        return $query->selectRaw($sql, $bindings);
    }

    public function scopeWhereQualityScoreBelow(Builder $query, int $maxScore = 60, int $staleHours = 24): Builder
    {
        return $query
            ->withQualityScore($staleHours)
            ->having('quality_score', '<=', $maxScore);
    }

    // Scopes for filtering newly imported products
    public function scopeWhereCjImported(Builder $query): Builder
    {
        return $query->whereNotNull('cj_imported_at');
    }

    public function scopeWhereCjImportedToday(Builder $query): Builder
    {
        return $query->whereDate('cj_imported_at', today());
    }

    public function scopeWhereCjImportedThisWeek(Builder $query): Builder
    {
        return $query->whereBetween('cj_imported_at', [now()->startOfWeek(), now()->endOfWeek()]);
    }

    public function scopeWhereCjImportedThisMonth(Builder $query): Builder
    {
        return $query->whereMonth('cj_imported_at', now()->month)
            ->whereYear('cj_imported_at', now()->year);
    }

    public function scopeWhereCjImportedBatch(Builder $query, string $batchId): Builder
    {
        return $query->where('cj_import_batch_id', $batchId);
    }

    public function scopeWhereRecentlyCjImported(Builder $query, int $hours = 24): Builder
    {
        return $query->where('cj_imported_at', '>=', now()->subHours($hours));
    }

    protected static function booted(): void
    {
        static::creating(function (self $product): void {
            // Ensure a slug exists for DB constraints and tests
            if (! $product->slug || trim((string) $product->slug) === '') {
                $name = (string) $product->name;
                $candidate = Str::slug($name);
                if ($candidate === '') {
                    $candidate = 'product-' . Str::random(8);
                }

                $product->slug = $candidate;
            }

            // Generate product code if not provided
            if (! $product->code || trim((string) $product->code) === '') {
                $product->code = self::generateProductCode();
            }
        });

        static::saving(function (self $product): void {
            $product->searchable_text = $product->generateSearchableText();
        });

        static::bootMarketAvailability();
    }

    public function generateSearchableText(): string
    {
        $parts = array_filter([
            $this->name,
            $this->description,
            $this->meta_title,
            $this->meta_description,
            $this->code,
            $this->category?->name,
            // Translated names/descriptions and curated keywords so every locale and synonym is searchable.
            $this->exists ? $this->translations()->get(['name', 'description'])->flatMap(fn ($t) => [$t->name, $t->description])->implode(' ') : null,
            implode(' ', (array) ($this->seo_metadata['keywords'] ?? [])),
        ]);

        $text = Str::ascii(implode(' ', $parts)); // portable: iconv TRANSLIT turns é into 'e on non-glibc
        $text = preg_replace('/[^a-zA-Z0-9\s]/', ' ', $text);
        $text = preg_replace('/\s+/', ' ', $text);

        return mb_strtolower(trim((string) $text));
    }

    /**
     * Generate a unique product code (SKU).
     * Format: PRD-{random 8 alphanumeric characters}
     */
    public static function generateProductCode(): string
    {
        do {
            $code = 'P' . strtoupper(Str::random(8));
        } while (self::where('code', $code)->exists());

        return $code;
    }
}

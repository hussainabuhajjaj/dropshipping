<?php

declare(strict_types=1);

namespace App\Models;

use App\Domain\Products\Models\Product as DomainProduct;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProductTranslation extends Model
{
    protected $fillable = [
        'product_id',
        'locale',
        'name',
        'description',
    ];

    protected static function booted(): void
    {
        // New French/Arabic names must reach search; refresh only the index, not the product (saving it runs SEO and sync observers).
        static::saved(function (self $translation): void {
            $product = config('typesense.enabled') ? Product::withoutGlobalScope(DomainProduct::MARKET_SCOPE)->find($translation->product_id) : null;
            if (! $product) {
                return;
            }
            try {
                app(\App\Services\Search\TypesenseSearchService::class)->upsert($product);
            } catch (\Throwable $e) {
                report($e); // search catches up on the next sync; never fail the translation for it
            }
        });
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(DomainProduct::class);
    }
}

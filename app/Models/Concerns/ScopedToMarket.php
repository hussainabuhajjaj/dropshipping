<?php

declare(strict_types=1);

namespace App\Models\Concerns;

use App\Support\StorefrontMarket;
use Illuminate\Database\Eloquent\Builder;

/**
 * Storefront content that belongs to one market (`market` = ci|uae) or to
 * every market (`market` = all). Storefront requests only ever see their own
 * market's rows; admin, queues and console see everything.
 */
trait ScopedToMarket
{
    public const MARKET_ALL = 'all';

    public static function bootScopedToMarket(): void
    {
        static::addGlobalScope('market', function (Builder $query): void {
            $market = StorefrontMarket::contextMarket();
            if ($market !== null) {
                $query->whereIn($query->qualifyColumn('market'), [$market, self::MARKET_ALL]);
            }
        });
    }

    public function initializeScopedToMarket(): void
    {
        $this->mergeFillable(['market']);
    }

    /** @return array<string, string> */
    public static function marketOptions(): array
    {
        return [
            StorefrontMarket::CI => "Côte d'Ivoire",
            StorefrontMarket::UAE => 'United Arab Emirates',
            self::MARKET_ALL => 'All markets',
        ];
    }
}

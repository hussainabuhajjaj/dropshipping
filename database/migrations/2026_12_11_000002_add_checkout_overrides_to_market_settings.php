<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Optional per-market checkout overrides. All nullable: null means "use the global
 * site_settings value", so CI (and every market) behaves exactly as before until an
 * admin sets a value. Amounts are in the same USD base unit as site_settings.
 * ship_from_warehouse_id is a prepared seam only; nothing reads it for routing yet.
 */
return new class extends Migration
{
    private const COLUMNS = [
        'tax_rate', 'tax_included', 'shipping_handling_fee', 'free_shipping_threshold',
        'min_cart_total', 'min_cart_total_enabled', 'ship_from_warehouse_id',
    ];

    public function up(): void
    {
        Schema::table('market_settings', function (Blueprint $table) {
            if (! Schema::hasColumn('market_settings', 'tax_rate')) {
                $table->decimal('tax_rate', 8, 4)->nullable();
            }
            if (! Schema::hasColumn('market_settings', 'tax_included')) {
                $table->boolean('tax_included')->nullable();
            }
            if (! Schema::hasColumn('market_settings', 'shipping_handling_fee')) {
                $table->decimal('shipping_handling_fee', 12, 2)->nullable();
            }
            if (! Schema::hasColumn('market_settings', 'free_shipping_threshold')) {
                $table->decimal('free_shipping_threshold', 12, 2)->nullable();
            }
            if (! Schema::hasColumn('market_settings', 'min_cart_total')) {
                $table->decimal('min_cart_total', 12, 2)->nullable();
            }
            if (! Schema::hasColumn('market_settings', 'min_cart_total_enabled')) {
                $table->boolean('min_cart_total_enabled')->nullable();
            }
            if (! Schema::hasColumn('market_settings', 'ship_from_warehouse_id')) {
                $table->unsignedBigInteger('ship_from_warehouse_id')->nullable()->index();
            }
        });

        \App\Services\Markets\MarketSettingsService::flush();
    }

    public function down(): void
    {
        foreach (self::COLUMNS as $column) {
            if (Schema::hasColumn('market_settings', $column)) {
                Schema::table('market_settings', function (Blueprint $table) use ($column) {
                    if ($column === 'ship_from_warehouse_id') {
                        $table->dropIndex(['ship_from_warehouse_id']);
                    }
                    $table->dropColumn($column);
                });
            }
        }

        \App\Services\Markets\MarketSettingsService::flush();
    }
};

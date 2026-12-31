<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Approved UAE prices in AED. An option without its own price uses the product's.
        foreach (['products', 'product_variants'] as $name) {
            Schema::table($name, fn (Blueprint $table) => $table->decimal('uae_price', 10, 2)->nullable());
        }

        // Four decimals, so AED 10 survives the trip through USD.
        Schema::table('market_settings', fn (Blueprint $table) => $table->decimal('shipping_flat_fee', 12, 4)->nullable());

        \App\Services\Markets\MarketSettingsService::flush();
    }

    public function down(): void
    {
        foreach (['products', 'product_variants'] as $name) {
            Schema::table($name, fn (Blueprint $table) => $table->dropColumn('uae_price'));
        }

        Schema::table('market_settings', fn (Blueprint $table) => $table->dropColumn('shipping_flat_fee'));

        \App\Services\Markets\MarketSettingsService::flush();
    }
};

<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->string('market', 16)->nullable()->after('payment_status');
            $table->string('base_currency', 3)->nullable()->after('market');
            $table->decimal('base_total', 14, 2)->nullable()->after('base_currency');
            $table->decimal('fx_rate_used', 20, 8)->nullable()->after('currency');
            $table->string('fx_rate_source', 32)->nullable()->after('fx_rate_used');
            $table->timestamp('fx_captured_at')->nullable()->after('fx_rate_source');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->dropColumn([
                'market',
                'base_currency',
                'base_total',
                'fx_rate_used',
                'fx_rate_source',
                'fx_captured_at',
            ]);
        });
    }
};

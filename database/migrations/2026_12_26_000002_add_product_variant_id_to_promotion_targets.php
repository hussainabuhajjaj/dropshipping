<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The option (colour) shown for a product inside a matching set.
        Schema::table('promotion_targets', function (Blueprint $table) {
            $table->foreignId('product_variant_id')->nullable()->after('target_id')->constrained()->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('promotion_targets', function (Blueprint $table) {
            $table->dropConstrainedForeignId('product_variant_id');
        });
    }
};

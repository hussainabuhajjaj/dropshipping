<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Existing codes were all made for Côte d'Ivoire, so they must not work in the UAE. */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('coupons', 'market')) {
            Schema::table('coupons', fn (Blueprint $table) => $table->string('market', 8)->default('ci')->index());
        }
    }

    public function down(): void
    {
        Schema::table('coupons', fn (Blueprint $table) => $table->dropColumn('market'));
    }
};

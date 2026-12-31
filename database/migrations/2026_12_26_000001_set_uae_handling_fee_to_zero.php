<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** UAE customers pay only CJ's delivery price. An empty value would inherit the global (CI) handling fee. */
    public function up(): void
    {
        DB::table('market_settings')
            ->where('market', 'uae')
            ->whereNull('shipping_handling_fee')
            ->update(['shipping_handling_fee' => 0]);
    }

    public function down(): void
    {
        // Not reversed: an admin may have chosen 0 themselves.
    }
};

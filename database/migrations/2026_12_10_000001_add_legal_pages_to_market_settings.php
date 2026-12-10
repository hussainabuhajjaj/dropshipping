<?php

use App\Models\MarketSetting;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('market_settings', function (Blueprint $table) {
            $table->json('legal_pages')->nullable()->after('seo');
        });

        // Starting UAE text; only written while empty so admin edits are never overwritten.
        $pages = [];
        foreach (array_keys(MarketSetting::LEGAL_PAGES) as $page) {
            foreach (['en', 'ar'] as $locale) {
                $file = database_path("data/legal/uae/{$page}.{$locale}.html");
                if (is_file($file)) {
                    $pages[$page][$locale] = trim((string) file_get_contents($file));
                }
            }
        }

        DB::table('market_settings')
            ->where('market', 'uae')
            ->whereNull('legal_pages')
            ->update(['legal_pages' => json_encode($pages, JSON_UNESCAPED_UNICODE)]);

        \App\Services\Markets\MarketSettingsService::flush();
    }

    public function down(): void
    {
        Schema::table('market_settings', function (Blueprint $table) {
            $table->dropColumn('legal_pages');
        });
    }
};

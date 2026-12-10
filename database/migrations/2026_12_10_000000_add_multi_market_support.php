<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Multi-market separation (CI / UAE).
 *
 * - products: explicit per-market availability. Every existing product keeps
 *   CI availability; nothing becomes visible in the UAE until an admin enables it.
 * - storefront content tables: a `market` column (ci | uae | all). Existing rows
 *   are CI-only so CI campaigns, heroes and links never leak into the UAE.
 * - market_settings: per-market contact / WhatsApp / locales / SEO.
 * - customers: preferred market + per-market preferences (locale, ...).
 */
return new class extends Migration
{
    /** Storefront content tables that become market-scoped. */
    private const CONTENT_TABLES = [
        'storefront_banners',
        'storefront_collections',
        'storefront_campaigns',
        'home_page_settings',
        'storefront_settings',
        'promotions',
    ];

    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->boolean('available_ci')->default(true)->index();
            $table->boolean('available_uae')->default(false)->index();
        });

        foreach (self::CONTENT_TABLES as $name) {
            if (Schema::hasTable($name) && ! Schema::hasColumn($name, 'market')) {
                Schema::table($name, function (Blueprint $table) {
                    $table->string('market', 8)->default('ci')->index();
                });
            }
        }

        Schema::table('customers', function (Blueprint $table) {
            $table->string('preferred_market', 8)->nullable();
            $table->json('market_preferences')->nullable();
        });

        Schema::create('market_settings', function (Blueprint $table) {
            $table->id();
            $table->string('market', 8)->unique();
            $table->string('default_locale', 5)->nullable();
            $table->json('supported_locales')->nullable();
            $table->string('whatsapp_number', 32)->nullable();
            $table->string('support_phone', 32)->nullable();
            $table->string('support_email')->nullable();
            $table->string('business_address')->nullable();
            $table->string('country_name')->nullable();
            $table->string('maps_url', 500)->nullable();
            $table->json('working_hours')->nullable();
            $table->json('social_links')->nullable();
            $table->json('seo')->nullable();
            $table->foreignId('updated_by')->nullable();
            $table->timestamps();
        });

        $now = now();
        DB::table('market_settings')->insert([
            // CI: empty contact fields fall back to the existing site settings,
            // so CI behaviour is unchanged until an admin edits this row.
            ['market' => 'ci', 'default_locale' => null, 'supported_locales' => null,
                'country_name' => "Côte d'Ivoire", 'created_at' => $now, 'updated_at' => $now],
            ['market' => 'uae', 'default_locale' => 'ar', 'supported_locales' => json_encode(['ar', 'en']),
                'country_name' => 'United Arab Emirates', 'created_at' => $now, 'updated_at' => $now],
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('market_settings');

        Schema::table('customers', function (Blueprint $table) {
            $table->dropColumn(['preferred_market', 'market_preferences']);
        });

        foreach (self::CONTENT_TABLES as $name) {
            if (Schema::hasTable($name) && Schema::hasColumn($name, 'market')) {
                Schema::table($name, function (Blueprint $table) {
                    $table->dropIndex(['market']);
                    $table->dropColumn('market');
                });
            }
        }

        Schema::table('products', function (Blueprint $table) {
            $table->dropIndex(['available_ci']);
            $table->dropIndex(['available_uae']);
            $table->dropColumn(['available_ci', 'available_uae']);
        });
    }
};

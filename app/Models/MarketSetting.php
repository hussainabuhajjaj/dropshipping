<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Per-market configuration (contact, WhatsApp, locales, SEO). One row per
 * market id (ci, uae). Read it through MarketSettingsService, never directly.
 */
class MarketSetting extends Model
{
    protected $fillable = [
        'market',
        'default_locale',
        'supported_locales',
        'whatsapp_number',
        'support_phone',
        'support_email',
        'business_address',
        'country_name',
        'maps_url',
        'working_hours',
        'social_links',
        'seo',
        'updated_by',
    ];

    protected $casts = [
        'supported_locales' => 'array',
        'working_hours' => 'array',
        'social_links' => 'array',
        'seo' => 'array',
    ];

    protected static function booted(): void
    {
        static::saving(function (self $setting): void {
            $setting->market = strtolower(trim((string) $setting->market));
            // Store WhatsApp numbers as bare international digits (wa.me format).
            $digits = preg_replace('/\D+/', '', (string) $setting->whatsapp_number);
            $setting->whatsapp_number = $digits !== '' ? $digits : null;
            if (auth()->id() !== null) {
                $setting->updated_by = auth()->id();
            }
        });

        static::saved(function (self $setting): void {
            \App\Services\Markets\MarketSettingsService::flush();

            $changes = array_diff_key($setting->getChanges(), array_flip(['updated_at', 'updated_by']));
            if ($changes === [] || auth()->id() === null) {
                return;
            }

            UserActivityLog::create([
                'user_id' => auth()->id(),
                'action' => 'market_settings.updated',
                'description' => "Updated {$setting->market} market settings",
                'model_type' => self::class,
                'model_id' => $setting->id,
                'properties' => ['market' => $setting->market, 'changed' => array_keys($changes)],
                'ip_address' => request()->ip(),
                'user_agent' => request()->userAgent(),
                'url' => request()->fullUrl(),
            ]);
        });
    }
}

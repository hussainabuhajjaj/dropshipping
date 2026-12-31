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
    /** Legal pages a market can override, keyed as in legal_pages[page][locale]. */
    public const LEGAL_PAGES = [
        'shipping_policy' => 'Shipping Policy',
        'refund_policy' => 'Refund & Returns Policy',
        'terms_of_service' => 'Terms of Service',
        'privacy_policy' => 'Privacy Policy',
        'cookie_policy' => 'Cookie Policy',
        'customs_disclaimer' => 'Customs, Duties & Taxes',
        'user_data_deletion' => 'User Data Deletion',
    ];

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
        'legal_pages',
        'tax_rate',
        'tax_included',
        'shipping_handling_fee',
        'shipping_flat_fee',
        'free_shipping_threshold',
        'min_cart_total',
        'min_cart_total_enabled',
        'ship_from_warehouse_id',
        'updated_by',
    ];

    /** site_settings checkout fields a market row may override (null = inherit). */
    public const CHECKOUT_OVERRIDES = [
        'tax_rate',
        'tax_included',
        'shipping_handling_fee',
        'shipping_flat_fee',
        'free_shipping_threshold',
        'min_cart_total',
        'min_cart_total_enabled',
    ];

    protected $casts = [
        'supported_locales' => 'array',
        'working_hours' => 'array',
        'social_links' => 'array',
        'seo' => 'array',
        'legal_pages' => 'array',
        'tax_rate' => 'float',
        'tax_included' => 'boolean',
        'shipping_handling_fee' => 'float',
        'shipping_flat_fee' => 'float',
        'free_shipping_threshold' => 'float',
        'min_cart_total' => 'float',
        'min_cart_total_enabled' => 'boolean',
        'ship_from_warehouse_id' => 'integer',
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

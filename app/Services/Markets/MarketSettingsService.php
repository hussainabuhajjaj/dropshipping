<?php

declare(strict_types=1);

namespace App\Services\Markets;

use App\Models\Customer;
use App\Models\MarketSetting;
use App\Models\SiteSetting;
use App\Support\StorefrontMarket;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;

/**
 * Single source for market-specific storefront configuration: locales,
 * contact / WhatsApp and SEO. Values come from the market_settings row,
 * with config/markets.php defaults. CI falls back to the global site
 * settings so its behaviour is unchanged until an admin edits the CI row;
 * other markets never inherit CI contact details.
 */
final class MarketSettingsService
{
    private const CACHE_KEY = 'market_settings:v1';

    public static function flush(): void
    {
        Cache::forget(self::CACHE_KEY);
    }

    public function row(?string $market): ?MarketSetting
    {
        if ($market === null) {
            return null;
        }

        $rows = Cache::remember(self::CACHE_KEY, now()->addMinutes(10), function (): array {
            return Schema::hasTable('market_settings')
                ? MarketSetting::query()->get()->keyBy('market')->all()
                : [];
        });

        return $rows[$market] ?? null;
    }

    /**
     * Global site settings with this market's non-null checkout overrides applied
     * (tax, handling fee, free-shipping threshold, cart minimum). Unknown market or
     * no overrides returns the site settings unchanged, so CI behaviour is preserved.
     */
    public function checkoutSettings(?string $market): ?SiteSetting
    {
        $site = Schema::hasTable('site_settings') ? SiteSetting::query()->first() : null;
        $row = $this->row($market);
        if ($row === null) {
            return $site;
        }

        $settings = $site ? clone $site : new SiteSetting();
        foreach (MarketSetting::CHECKOUT_OVERRIDES as $field) {
            if ($row->getAttribute($field) !== null) {
                $settings->setAttribute($field, $row->getAttribute($field));
            }
        }

        return $settings;
    }

    /**
     * Prepared seam for market-specific ship-to warehouse resolution: the configured
     * warehouse id, or null to keep the current default-warehouse behaviour. Not yet
     * used by cart/fulfilment routing (UAE routing stays inactive).
     */
    public function shipFromWarehouseId(?string $market): ?int
    {
        return $this->row($market)?->ship_from_warehouse_id;
    }

    /**
     * Market-specific legal page HTML for a locale (falling back to English),
     * or null so the caller keeps the site-wide SiteSetting text.
     */
    public function legalPage(?string $market, string $page, ?string $locale): ?string
    {
        $pages = $this->row($market)?->legal_pages ?? [];
        $locale = strtolower(substr((string) $locale, 0, 2));
        $html = $pages[$page][$locale] ?? null;
        $html = is_string($html) && trim(strip_tags($html)) !== '' ? $html : ($pages[$page]['en'] ?? null);

        return is_string($html) && trim(strip_tags($html)) !== '' ? $html : null;
    }

    /** @return list<string> */
    public function supportedLocales(string $market): array
    {
        $locales = $this->row($market)?->supported_locales
            ?: (array) config("markets.markets.{$market}.locales.supported", []);

        return array_values(array_filter(
            array_map(static fn ($l) => strtolower(trim((string) $l)), $locales),
            static fn (string $l): bool => $l !== '' && is_file(resource_path("lang/{$l}.json"))
        ));
    }

    public function defaultLocale(string $market): ?string
    {
        $supported = $this->supportedLocales($market);
        $default = strtolower((string) ($this->row($market)?->default_locale
            ?: config("markets.markets.{$market}.locales.default", '')));

        return in_array($default, $supported, true) ? $default : ($supported[0] ?? null);
    }

    /**
     * Locale for a market that defines its own locales (UAE). Returns null for
     * markets that keep the legacy locale resolution (CI). Order: explicit
     * per-market session choice, the customer's saved choice for this market,
     * then the market default — a CI "fr" choice never leaks in.
     */
    public function resolveLocale(?string $market, Request $request): ?string
    {
        if ($market === null || $this->supportedLocales($market) === []) {
            return null;
        }

        $customer = $request->user('customer');
        $candidates = [
            $request->hasSession() ? $request->session()->get(self::localeSessionKey($market)) : null,
            $customer instanceof Customer ? ($customer->market_preferences[$market]['locale'] ?? null) : null,
        ];

        foreach ($candidates as $candidate) {
            if (is_string($candidate) && in_array($candidate, $this->supportedLocales($market), true)) {
                return $candidate;
            }
        }

        return $this->defaultLocale($market);
    }

    /**
     * Remember a language choice for one market only (session + customer), so
     * picking Arabic in the UAE never changes the CI language. Returns the
     * locale actually stored, or null when the market keeps legacy locales.
     */
    public function rememberLocale(?string $market, string $locale, Request $request): ?string
    {
        $supported = $market !== null ? $this->supportedLocales($market) : [];
        if ($supported === []) {
            return null;
        }

        $locale = in_array($locale, $supported, true) ? $locale : (string) $this->defaultLocale($market);
        if ($request->hasSession()) {
            $request->session()->put(self::localeSessionKey($market), $locale);
        }

        $customer = $request->user('customer');
        if ($customer instanceof Customer) {
            $prefs = (array) ($customer->market_preferences ?? []);
            $prefs[$market] = array_merge((array) ($prefs[$market] ?? []), ['locale' => $locale]);
            $customer->forceFill(['market_preferences' => $prefs])->save();
        }

        return $locale;
    }

    public static function localeSessionKey(string $market): string
    {
        // Not under "locale": SetLocale stores a plain string there and would erase it.
        return "market_locale.{$market}";
    }

    public static function isRtl(string $locale): bool
    {
        return in_array(substr($locale, 0, 2), ['ar', 'he', 'fa', 'ur'], true);
    }

    /**
     * @return array{whatsapp:?string,whatsapp_digits:?string,whatsapp_url:?string,phone:?string,email:?string,address:?string,business_name:?string,licence:?string,
     *     country:?string,maps_url:?string,hours:?string,social_links:array}
     */
    public function contact(?string $market, ?string $locale = null): array
    {
        $row = $this->row($market);
        $site = $market === StorefrontMarket::CI && Schema::hasTable('site_settings')
            ? SiteSetting::query()->first()
            : null;

        $hours = $row?->working_hours;
        $hours = is_array($hours) ? ($hours[$locale] ?? $hours['en'] ?? (reset($hours) ?: null)) : null;

        // Display value keeps the CI site setting's own formatting; links use digits.
        $display = $row?->whatsapp_number ? '+'.$row->whatsapp_number : ($site?->support_whatsapp ?: null);
        $digits = preg_replace('/\D+/', '', (string) $display);
        $digits = $digits !== '' ? $digits : null;

        return [
            'whatsapp' => $digits !== null ? $display : null,
            'whatsapp_digits' => $digits,
            'whatsapp_url' => $digits !== null ? 'https://wa.me/'.$digits : null,
            'phone' => $row?->support_phone ?: $site?->support_phone,
            'email' => $row?->support_email ?: $site?->support_email,
            'address' => $row?->business_address,
            'business_name' => config("markets.markets.{$market}.business.name.".($locale === 'ar' ? 'ar' : 'en')),
            'licence' => config("markets.markets.{$market}.business.licence"),
            'country' => $row?->country_name ?: config("markets.markets.{$market}.label"),
            'maps_url' => $row?->maps_url,
            'hours' => $hours ?: $site?->support_hours,
            'social_links' => array_values(array_filter((array) ($row?->social_links ?? []))),
        ];
    }

    public function whatsappUrl(?string $market, ?string $message = null): ?string
    {
        $url = $this->contact($market)['whatsapp_url'];

        return $url !== null && $message !== null && $message !== ''
            ? $url.'?text='.rawurlencode($message)
            : $url;
    }

    /** @return array{title:?string,description:?string,image:?string} */
    public function seo(?string $market, string $locale): array
    {
        $seo = (array) ($this->row($market)?->seo ?? []);
        $localized = (array) ($seo[$locale] ?? []);

        return [
            'title' => ($localized['title'] ?? null) ?: null,
            'description' => ($localized['description'] ?? null) ?: null,
            'image' => ($seo['og_image'] ?? null) ?: null,
        ];
    }
}

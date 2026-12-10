<?php

declare(strict_types=1);

namespace App\Services\Account;

use App\Models\Customer;
use App\Services\User\UserPreferenceService;

class PreferencesService
{
    /**
     * Languages offered in the request's market: a market with its own locales (UAE: ar/en)
     * uses them, CI keeps the site-wide list.
     *
     * @return list<string>
     */
    public function languages(): array
    {
        return $this->marketLocales()
            ?: array_keys((array) config('localization.supported', ['en' => 'English', 'fr' => 'Français']));
    }

    /** @return list<string> */
    private function marketLocales(): array
    {
        $market = $this->ownLocaleMarket();

        return $market !== null ? app(\App\Services\Markets\MarketSettingsService::class)->supportedLocales($market) : [];
    }

    private function ownLocaleMarket(): ?string
    {
        $market = \App\Support\StorefrontMarket::currentMarket(request());
        if ($market === null) {
            return null;
        }

        return app(\App\Services\Markets\MarketSettingsService::class)->supportedLocales($market) !== [] ? $market : null;
    }

    public function lookups(): array
    {
        $languages = $this->languages();
        $markets = $this->marketOptions();
        $countries = array_values(array_unique(array_column($markets, 'country')));
        $currencies = array_values(array_unique(array_column($markets, 'currency')));

        return [
            'countries' => $countries,
            'currencies' => $currencies,
            'markets' => $markets,
            'sizes' => [
                'US',
                'EU',
                'UK',
                'Asia',
            ],
            'languages' => array_values($languages),
            'currency_rates' => app(UserPreferenceService::class)->getCurrencyRates(),
            'currency_decimals' => app(UserPreferenceService::class)->getCurrencyDecimals(),
        ];
    }

    public function defaults(): array
    {
        $defaultCountry = strtoupper((string) config('markets.default_country', 'CI'));
        if (! \App\Support\StorefrontMarket::isCountryEnabled($defaultCountry)) {
            $defaultCountry = 'CI';
        }
        $market = \App\Support\StorefrontMarket::marketForCountry($defaultCountry);
        $marketDefinition = $market !== null ? config("markets.markets.{$market}", []) : [];

        return [
            'country' => (string) ($marketDefinition['label'] ?? $defaultCountry),
            'currency' => strtoupper((string) ($marketDefinition['currency'] ?? 'XOF')),
            'size' => 'US',
            'language' => (string) config('app.locale', 'en'),
            'notifications' => [
                'push' => false,
                'email' => false,
                'sms' => false,
            ],
        ];
    }

    public function getPreferences(Customer $customer): array
    {
        $metadata = is_array($customer->metadata ?? null) ? $customer->metadata : [];
        $stored = is_array($metadata['preferences'] ?? null) ? $metadata['preferences'] : [];
        $defaults = $this->defaults();

        $resolvedCurrency = $customer->preferred_currency
            ?? ($stored['currency'] ?? null)
            ?? $defaults['currency'];
        $resolvedLanguage = $customer->preferred_language
            ?? $customer->locale
            ?? ($stored['language'] ?? null)
            ?? $defaults['language'];

        $stored['currency'] = $this->normalizeCurrency(is_string($resolvedCurrency) ? $resolvedCurrency : $defaults['currency']);
        $stored['language'] = $this->normalizeLanguage(is_string($resolvedLanguage) ? $resolvedLanguage : $defaults['language']);

        // A market with its own locales keeps its language apart, so UAE Arabic never changes CI.
        if (($market = $this->ownLocaleMarket()) !== null) {
            $settings = app(\App\Services\Markets\MarketSettingsService::class);
            $marketLocale = data_get($customer->market_preferences, "{$market}.locale");
            $stored['language'] = in_array($marketLocale, $settings->supportedLocales($market), true)
                ? $marketLocale
                : (string) $settings->defaultLocale($market);
        }

        return array_replace_recursive($defaults, $stored);
    }

    public function updatePreferences(Customer $customer, array $data): array
    {
        $current = $this->getPreferences($customer);
        $incoming = $data;

        if (isset($incoming['country']) && ! \App\Support\StorefrontMarket::isMarketEnabled('uae')) {
            $country = strtoupper(trim((string) $incoming['country']));
            $uaeLabel = strtoupper(trim((string) config('markets.markets.uae.label', 'United Arab Emirates')));
            if (in_array($country, ['AE', 'ARE', 'UAE', $uaeLabel], true)) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'country' => ['The United Arab Emirates market is not currently available.'],
                ]);
            }
        }

        if (isset($incoming['notifications']) && ! is_array($incoming['notifications'])) {
            unset($incoming['notifications']);
        }

        if (isset($incoming['currency']) && is_string($incoming['currency'])) {
            $incoming['currency'] = $this->normalizeCurrency($incoming['currency']);
            // Legacy user preferences only accept XOF. Keep their session/event
            // behavior for CI; UAE currency is stored on the customer record
            // without widening the website-wide preference service.
            if ($incoming['currency'] === 'XOF') {
                app(UserPreferenceService::class)->setCurrency($incoming['currency']);
            }
            if ($customer->preferred_currency !== $incoming['currency']) {
                $customer->preferred_currency = $incoming['currency'];
            }
        }

        if (isset($incoming['language']) && is_string($incoming['language']) && ($market = $this->ownLocaleMarket()) !== null) {
            $prefs = (array) ($customer->market_preferences ?? []);
            $prefs[$market] = array_merge((array) ($prefs[$market] ?? []), [
                'locale' => $this->normalizeLanguage($incoming['language']),
            ]);
            $customer->market_preferences = $prefs;
            unset($incoming['language']);
        }

        if (isset($incoming['language']) && is_string($incoming['language'])) {
            $incoming['language'] = $this->normalizeLanguage($incoming['language']);
            app(UserPreferenceService::class)->setLanguage($incoming['language']);
            if ($customer->preferred_language !== $incoming['language']) {
                $customer->preferred_language = $incoming['language'];
            }
            if ($customer->locale !== $incoming['language']) {
                $customer->locale = $incoming['language'];
            }
        }

        $updated = array_replace_recursive($current, $incoming);

        $metadata = is_array($customer->metadata ?? null) ? $customer->metadata : [];
        $metadata['preferences'] = $updated;
        $customer->metadata = $metadata;
        $customer->save();

        return $updated;
    }

    private function normalizeCurrency(string $currency): string
    {
        $value = strtoupper(trim($currency));
        $value = match ($value) {
            'USD ($)' => 'USD',
            'CFA (XFA)', 'CFA (XOF)', 'XFA', 'XFC', 'XAF' => 'XOF',
            default => $value,
        };

        $marketCurrencies = array_map(
            static fn (array $market): string => strtoupper((string) ($market['currency'] ?? '')),
            \App\Support\StorefrontMarket::availableMarketDefinitions()
        );

        return in_array($value, $marketCurrencies, true)
            ? $value
            : strtoupper((string) ($this->defaults()['currency'] ?? 'XOF'));
    }

    /** @return list<array{id:string,label:string,country:string,country_codes:array,currency:string,checkout_enabled:bool}> */
    private function marketOptions(): array
    {
        $options = [];

        foreach (\App\Support\StorefrontMarket::availableMarketDefinitions() as $id => $market) {
            $countryCodes = array_values(array_unique(array_map(
                static fn (mixed $code): string => strtoupper(trim((string) $code)),
                (array) ($market['countries'] ?? [])
            )));
            $currency = strtoupper(trim((string) ($market['currency'] ?? '')));

            if ($countryCodes === [] || $currency === '') {
                continue;
            }

            $marketCheckoutEnabled = (bool) config("markets.checkout_enabled.{$id}", false);

            $options[] = [
                'id' => (string) $id,
                'label' => (string) ($market['label'] ?? $countryCodes[0]),
                'country' => (string) ($market['label'] ?? $countryCodes[0]),
                'country_codes' => $countryCodes,
                'currency' => $currency,
                'checkout_enabled' => $marketCheckoutEnabled,
                'market_checkout_enabled' => $marketCheckoutEnabled,
                'checkout_disabled_reason' => $marketCheckoutEnabled ? null : 'market_checkout_disabled',
            ];
        }

        return $options;
    }

    private function normalizeLanguage(string $language): string
    {
        $value = strtolower(trim($language));
        $value = match ($value) {
            'english' => 'en',
            'french', 'français', 'francais' => 'fr',
            'arabic', 'العربية' => 'ar',
            default => substr($value, 0, 2),
        };

        $supported = $this->languages();
        if (! in_array($value, $supported, true)) {
            return (string) config('app.locale', 'en');
        }

        return $value;
    }
}

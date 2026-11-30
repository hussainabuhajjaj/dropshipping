<?php

declare(strict_types=1);

namespace App\Services\Account;

use App\Models\Customer;
use App\Services\User\UserPreferenceService;

class PreferencesService
{
    public function lookups(): array
    {
        $languages = array_keys((array) config('localization.supported', ['en' => 'English', 'fr' => 'Français']));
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
            $mobileCheckoutEnabled = $marketCheckoutEnabled && (string) $id === 'ci';

            $options[] = [
                'id' => (string) $id,
                'label' => (string) ($market['label'] ?? $countryCodes[0]),
                'country' => (string) ($market['label'] ?? $countryCodes[0]),
                'country_codes' => $countryCodes,
                'currency' => $currency,
                'checkout_enabled' => $mobileCheckoutEnabled,
                'market_checkout_enabled' => $marketCheckoutEnabled,
                'checkout_disabled_reason' => (string) $id === 'uae'
                    ? 'mobile_payment_provider_not_supported'
                    : ($marketCheckoutEnabled ? null : 'market_checkout_disabled'),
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
            default => substr($value, 0, 2),
        };

        $supported = array_keys((array) config('localization.supported', ['en' => 'English', 'fr' => 'Français']));
        if (! in_array($value, $supported, true)) {
            return (string) config('app.locale', 'en');
        }

        return $value;
    }
}

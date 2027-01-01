<?php

declare(strict_types=1);

namespace App\Support;

use App\Services\Analytics\VisitorLocationResolver;
use Illuminate\Http\Request;

/**
 * Minimal market resolution for the storefront.
 *
 * Checkout shipping destination remains authoritative. Storefront display
 * resolution order is:
 *   1. Request query parameter (?country=AE) — explicit shareable link.
 *   2. Explicit session override ('storefront_market_country') — set by the
 *      storefront selector (see MarketController).
 *   3. Previously detected visitor country.
 *   4. Existing VisitorLocationResolver detection.
 *   5. Unknown — the UI asks the visitor to choose a market.
 */
final class StorefrontMarket
{
    public const CI = 'ci';

    public const UAE = 'uae';

    public const SESSION_KEY = 'storefront_market_country';

    public const DETECTED_COUNTRY_SESSION_KEY = 'storefront_detected_country';

    public const SELECTION_REQUIRED_SESSION_KEY = 'storefront_market_selection_required';

    /** Country codes that map to the UAE market. */
    private const UAE_COUNTRIES = ['AE', 'ARE', 'UAE'];

    /** Country codes that map to the CI market. */
    private const CI_COUNTRIES = ['CI', 'CIV'];

    public static function defaultCountry(): string
    {
        return (string) config('markets.default_country', 'CI');
    }

    public static function resolveCountry(?Request $request = null): ?string
    {
        return self::resolveStorefrontState($request)['country'];
    }

    public static function marketForCountry(?string $country): ?string
    {
        $code = strtoupper(trim((string) $country));

        if (in_array($code, self::UAE_COUNTRIES, true)) {
            return self::UAE;
        }

        if (in_array($code, self::CI_COUNTRIES, true)) {
            return self::CI;
        }

        return null;
    }

    public static function isMarketEnabled(string $market): bool
    {
        return match (strtolower(trim($market))) {
            self::CI => true,
            self::UAE => (bool) config('markets.uae_enabled', false),
            default => false,
        };
    }

    public static function isCountryEnabled(?string $country): bool
    {
        $market = self::marketForCountry($country);

        return $market !== null && self::isMarketEnabled($market);
    }

    /** @return array<string, array<string, mixed>> */
    public static function availableMarketDefinitions(): array
    {
        return array_filter(
            (array) config('markets.markets', []),
            static fn (array $definition, string $id): bool => self::isMarketEnabled($id),
            ARRAY_FILTER_USE_BOTH
        );
    }

    /**
     * Strict market resolution for checkout/payment flows.
     *
     * Unknown countries must fail explicitly instead of silently falling back
     * to CI. Browsing-market callers use the nullable marketForCountry().
     */
    public static function marketForCountryOrFail(?string $country): string
    {
        $code = strtoupper(trim((string) $country));

        if ($code === '') {
            throw new \InvalidArgumentException('Shipping country is required.');
        }

        if (in_array($code, self::UAE_COUNTRIES, true)) {
            return self::UAE;
        }

        if (in_array($code, self::CI_COUNTRIES, true)) {
            return self::CI;
        }

        throw new \InvalidArgumentException("Unsupported shipping country: {$code}.");
    }

    /** All market ids known to the platform, enabled or not. */
    public static function all(): array
    {
        return [self::CI, self::UAE];
    }

    /** products.* boolean column that marks availability in a market. */
    public static function availabilityColumn(string $market): string
    {
        $market = strtolower(trim($market));

        if (! in_array($market, self::all(), true)) {
            throw new \InvalidArgumentException("Unknown market: {$market}");
        }

        return 'available_'.$market;
    }

    /**
     * Market whose catalog/content the current storefront request may see, or
     * null outside a storefront request (admin, queue, console) so those see
     * everything. An unresolved storefront market uses the default (CI)
     * catalog, which is what unknown visitors saw before markets existed.
     */
    public static function contextMarket(): ?string
    {
        if (app()->runningInConsole() && ! app()->runningUnitTests()) {
            return null;
        }

        $request = request();
        $state = $request->attributes->get(\App\Http\Middleware\ResolveStorefrontMarket::REQUEST_ATTRIBUTE);
        if (! is_array($state)) {
            return null;
        }

        // Historical views and payment callbacks must still load products an
        // order was placed with, whatever market the visitor browses now. Starting
        // a payment is not one of them: it prices the cart, codes and offers.
        if (! $request->is('paystack/initialize') && $request->is(
            'orders', 'orders/*', '*/orders', '*/orders/*',
            'account', 'account/*', '*/account/*',
            'returns', 'returns/*', '*/returns', '*/returns/*',
            'paystack/*', 'payments/*/callback', 'stripe/*', 'webhooks/*', '*/webhooks/*', 'korapay/*',
        )) {
            return null;
        }

        // App pinning (checkout pins to the shipping country) wins over browsing.
        $pinned = app(\App\Services\Pricing\MarketPriceContext::class)->market();

        return $pinned ?? $state['market'] ?? self::marketForCountry(self::defaultCountry()) ?? self::CI;
    }

    public static function currentMarket(?Request $request = null): ?string
    {
        return self::resolveStorefrontState($request)['market'];
    }

    public static function isUaeCountry(?string $country): bool
    {
        return self::marketForCountry($country) === self::UAE;
    }

    /** Only the UAE store sells without an account. */
    public static function guestCheckoutAllowed(?string $market): bool
    {
        return $market === self::UAE && self::checkoutEnabledForMarket($market);
    }

    public static function checkoutEnabledForMarket(string $market): bool
    {
        return (bool) config(
            'markets.checkout_enabled.'.strtolower(trim($market)),
            false
        );
    }

    /**
     * @return array{country:?string,market:?string,currency:?string,source:string,selection_required:bool}
     */
    public static function resolveStorefrontState(?Request $request = null): array
    {
        $resolved = $request?->attributes->get(\App\Http\Middleware\ResolveStorefrontMarket::REQUEST_ATTRIBUTE);
        if (is_array($resolved)) {
            return $resolved;
        }

        if ($request !== null && $request->query('country') !== null) {
            return self::stateForCountry($request->query('country'), 'query');
        }

        $manual = session(self::SESSION_KEY);
        if (self::isSupportedStorefrontCountry($manual)) {
            return self::stateForCountry($manual, 'manual');
        }

        $detected = session(self::DETECTED_COUNTRY_SESSION_KEY);
        if (self::isSupportedStorefrontCountry($detected)) {
            return self::stateForCountry($detected, 'detected');
        }

        if ($request !== null) {
            $country = app(VisitorLocationResolver::class)->resolve($request)['country_code'] ?? null;

            if (self::isSupportedStorefrontCountry($country)) {
                $country = strtoupper((string) $country);
                session([self::DETECTED_COUNTRY_SESSION_KEY => $country]);
                session()->forget(self::SELECTION_REQUIRED_SESSION_KEY);

                return self::stateForCountry($country, 'detected');
            }
        }

        session([self::SELECTION_REQUIRED_SESSION_KEY => true]);

        return [
            'country' => null,
            'market' => null,
            'currency' => null,
            'source' => 'unknown',
            'selection_required' => true,
        ];
    }

    /** @return array{country:?string,market:?string,currency:?string,source:string,selection_required:bool} */
    private static function stateForCountry(mixed $country, string $source): array
    {
        $country = strtoupper(trim((string) $country));

        if (! self::isSupportedStorefrontCountry($country)) {
            return [
                'country' => null,
                'market' => null,
                'currency' => null,
                'source' => 'invalid',
                'selection_required' => true,
            ];
        }

        $market = self::marketForCountry($country);
        if ($market === null || ! self::isMarketEnabled($market)) {
            return [
                'country' => null,
                'market' => null,
                'currency' => null,
                'source' => 'disabled',
                'selection_required' => true,
            ];
        }

        return [
            'country' => $country,
            'market' => $market,
            'currency' => strtoupper((string) config("markets.markets.{$market}.currency")),
            'source' => $source,
            'selection_required' => false,
        ];
    }

    private static function isSupportedStorefrontCountry(mixed $country): bool
    {
        return self::isCountryEnabled(is_string($country) ? $country : null);
    }
}

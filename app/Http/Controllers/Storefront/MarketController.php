<?php

declare(strict_types=1);

namespace App\Http\Controllers\Storefront;

use App\Http\Controllers\Controller;
use App\Services\Pricing\MarketPriceContext;
use App\Support\StorefrontMarket;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * Minimal storefront market selector (Phase 1 — UAE).
 *
 * Stores ONLY a display preference in the session ('storefront_market_country').
 * It is never authoritative for checkout correctness: CheckoutController and
 * PaymentController re-pin the market from the submitted shipping country,
 * which always wins over this session value.
 */
class MarketController extends Controller
{
    /**
     * Country codes accepted by the Phase 1 selector. Unknown countries are
     * rejected so a typo cannot silently switch a visitor to a wrong market.
     */
    private const ALLOWED = ['CI', 'AE'];

    public function selection(Request $request): \Inertia\Response
    {
        $disabledCountry = strtoupper(trim((string) $request->query('disabled_market', '')));

        return Inertia::render('Market/Select', [
            'returnTo' => $this->storefrontReturnPath($request->query('return_to')) ?? '/',
            'disabledMarketMessage' => $disabledCountry === 'AE'
                ? 'The United Arab Emirates market is not available yet. Choose Côte d’Ivoire to continue.'
                : null,
            'markets' => collect(StorefrontMarket::availableMarketDefinitions())
                ->map(fn (array $market, string $id) => [
                    'id' => $id,
                    'label' => (string) ($market['label'] ?? $id),
                    'country' => strtoupper((string) ($market['countries'][0] ?? '')),
                    'currency' => strtoupper((string) ($market['currency'] ?? '')),
                ])
                ->values()
                ->all(),
        ]);
    }

    public function update(Request $request, string $country): Response
    {
        $country = strtoupper(trim($country));
        $session = $request->session();

        if (! in_array($country, self::ALLOWED, true)) {
            return response()->json([
                'ok' => false,
                'message' => 'Unsupported market country.',
            ], 422);
        }

        $market = StorefrontMarket::marketForCountry($country);
        if ($market === null || ! StorefrontMarket::isMarketEnabled($market)) {
            return response()->json([
                'ok' => false,
                'code' => 'market_disabled',
                'message' => 'The requested shopping market is not currently available.',
            ], 422);
        }

        $session->put(StorefrontMarket::SESSION_KEY, $country);
        $session->forget([
            StorefrontMarket::DETECTED_COUNTRY_SESSION_KEY,
            StorefrontMarket::SELECTION_REQUIRED_SESSION_KEY,
        ]);

        $customer = $request->user('customer');
        if ($customer instanceof \App\Models\Customer && $customer->preferred_market !== $market) {
            $customer->forceFill(['preferred_market' => $market])->save();
        }

        // Reset the request-scoped price cache so later reads in this same
        // request (if any) do not serve stale prices for the old market.
        app(MarketPriceContext::class)->setCountry($country);

        $payload = [
            'ok' => true,
            'country' => $country,
            'market' => $market,
            'currency' => app(\App\Services\Currency\MarketMoneyService::class)
                ->currencyForMarket($market),
            'label' => (string) config("markets.markets.{$market}.label", $country),
        ];

        if ($request->header('X-Inertia')) {
            $returnTo = $this->storefrontReturnPath($request->input('return_to'));
            return $returnTo !== null ? redirect()->to($returnTo) : back();
        }

        return response()->json($payload);
    }

    private function storefrontReturnPath(mixed $candidate): ?string
    {
        if (! is_string($candidate) || $candidate === '' || ! str_starts_with($candidate, '/')
            || str_starts_with($candidate, '//') || str_contains($candidate, '\\')
            || preg_match('/[\r\n]/', $candidate)) {
            return null;
        }

        $parts = parse_url($candidate);
        if ($parts === false || isset($parts['scheme']) || isset($parts['host'])
            || isset($parts['user']) || isset($parts['pass'])) {
            return null;
        }

        $path = (string) ($parts['path'] ?? '/');
        if (! str_starts_with($path, '/') || str_starts_with($path, '//')) {
            return null;
        }

        parse_str((string) ($parts['query'] ?? ''), $query);
        unset($query['country']);

        return $path.($query === [] ? '' : '?'.http_build_query($query));
    }
}

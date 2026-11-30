<?php

declare(strict_types=1);

namespace App\Http\Controllers\Storefront;

use App\Http\Controllers\Controller;
use App\Services\Pricing\MarketPriceContext;
use App\Support\MarketAuthDebug;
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
        $sessionIdBefore = $session->getId();
        $stateBefore = StorefrontMarket::resolveStorefrontState($request);
        $common = MarketAuthDebug::requestContext($request);
        MarketAuthDebug::log('request_start', $request, [
            ...$common,
            'country_parameter' => $country,
            'session_key_names' => array_keys($session->all()),
        ]);
        MarketAuthDebug::log('auth_before', $request, [
            'authenticated' => $request->user('customer') !== null,
            'user_id' => $request->user('customer')?->getAuthIdentifier(),
            'guard' => 'customer',
            'session_has_market' => $session->has(StorefrontMarket::SESSION_KEY),
            'session_market' => $session->get(StorefrontMarket::SESSION_KEY),
            'session_has_locale' => $session->has('locale'),
        ]);
        MarketAuthDebug::log('controller_enter', $request, [
            'country' => $country,
            'authenticated' => $request->user('customer') !== null,
            'user_id' => $request->user('customer')?->getAuthIdentifier(),
            'current_market_before' => $stateBefore['market'],
            'session_market_before' => $session->get(StorefrontMarket::SESSION_KEY),
            'selection_required_before' => $stateBefore['selection_required'],
        ]);

        if (! in_array($country, self::ALLOWED, true)) {
            $response = response()->json([
                'ok' => false,
                'message' => 'Unsupported market country.',
            ], 422);

            $this->logResponse($request, $response, $stateBefore);

            return $response;
        }

        $market = StorefrontMarket::marketForCountry($country);
        if ($market === null || ! StorefrontMarket::isMarketEnabled($market)) {
            $response = response()->json([
                'ok' => false,
                'code' => 'market_disabled',
                'message' => 'The requested shopping market is not currently available.',
            ], 422);

            $this->logResponse($request, $response, $stateBefore);

            return $response;
        }

        MarketAuthDebug::log('session_before', $request, $this->sessionLogFields($request, $sessionIdBefore));
        $session->put(StorefrontMarket::SESSION_KEY, $country);
        $session->forget([
            StorefrontMarket::DETECTED_COUNTRY_SESSION_KEY,
            StorefrontMarket::SELECTION_REQUIRED_SESSION_KEY,
        ]);
        MarketAuthDebug::log('session_after', $request, $this->sessionLogFields($request, $sessionIdBefore));
        MarketAuthDebug::log('market_session_write', $request, [
            'requested_country' => $country,
            'stored_country' => $session->get(StorefrontMarket::SESSION_KEY),
            'session_market_after' => $session->get(StorefrontMarket::SESSION_KEY),
            'authenticated' => $request->user('customer') !== null,
            'user_id' => $request->user('customer')?->getAuthIdentifier(),
        ]);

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
            $response = $returnTo !== null ? redirect()->to($returnTo) : back();
            $this->logResponse($request, $response, $stateBefore);

            return $response;
        }

        $response = response()->json($payload);
        $this->logResponse($request, $response, $stateBefore);

        return $response;
    }

    /** @return array<string, mixed> */
    private function sessionLogFields(Request $request, string $sessionIdBefore): array
    {
        $session = $request->session();

        return [
            'session_has_market' => $session->has(StorefrontMarket::SESSION_KEY),
            'session_market' => $session->get(StorefrontMarket::SESSION_KEY),
            'session_key_names' => array_keys($session->all()),
            'authenticated' => $request->user('customer') !== null,
            'user_id' => $request->user('customer')?->getAuthIdentifier(),
            'session_id_changed' => $sessionIdBefore !== $session->getId(),
        ];
    }

    /** @param array{country:?string,market:?string,currency:?string,source:string,selection_required:bool} $stateBefore */
    private function logResponse(Request $request, Response $response, array $stateBefore): void
    {
        $target = $response->headers->get('Location');
        MarketAuthDebug::log('controller_response', $request, [
            'status' => $response->getStatusCode(),
            'response_class' => $response::class,
            'redirect_url_path' => MarketAuthDebug::locationPath($target),
            'authenticated' => $request->user('customer') !== null,
            'user_id' => $request->user('customer')?->getAuthIdentifier(),
            'market' => $stateBefore['market'],
            'selection_required' => $stateBefore['selection_required'],
        ]);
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

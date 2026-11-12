<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Services\Pricing\MarketPriceContext;
use App\Support\StorefrontMarket;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class ResolveStorefrontMarket
{
    public const REQUEST_ATTRIBUTE = 'storefront_market_state';

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->is('api/*')) {
            $requestedMarket = $request->input('market', $request->query('market', $request->header('X-Market')));
            $requestedCountry = $request->input('country', $request->query('country'));
            $marketFromRequest = is_string($requestedMarket)
                ? $this->resolveMarketIdentifier($requestedMarket)
                : null;
            $countryFromRequest = is_string($requestedCountry)
                ? StorefrontMarket::marketForCountry($requestedCountry)
                : null;

            if (! StorefrontMarket::isMarketEnabled(StorefrontMarket::UAE)
                && ($marketFromRequest === StorefrontMarket::UAE || $countryFromRequest === StorefrontMarket::UAE)) {
                return response()->json([
                    'success' => false,
                    'code' => 'market_disabled',
                    'message' => 'The United Arab Emirates market is not currently available.',
                    'errors' => [
                        'market' => ['The requested shopping market is not currently available.'],
                    ],
                ], 422);
            }
        }

        $state = StorefrontMarket::resolveStorefrontState($request);
        $request->attributes->set(self::REQUEST_ATTRIBUTE, $state);

        app(MarketPriceContext::class)->setCountry($state['country']);

        return $next($request);
    }

    private function resolveMarketIdentifier(string $value): ?string
    {
        $normalized = strtolower(trim($value));

        return match ($normalized) {
            StorefrontMarket::CI => StorefrontMarket::CI,
            StorefrontMarket::UAE => StorefrontMarket::UAE,
            default => StorefrontMarket::marketForCountry($value),
        };
    }
}

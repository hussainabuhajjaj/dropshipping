<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Support\StorefrontMarket;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RequireStorefrontMarketSelection
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! in_array($request->method(), ['GET', 'HEAD'], true)
            || $this->isIndependentRoute($request)
            || $this->isSearchCrawler($request)) {
            return $next($request);
        }

        $queryCountry = is_string($request->query('country')) ? $request->query('country') : null;
        if ($queryCountry !== null && StorefrontMarket::marketForCountry($queryCountry) === StorefrontMarket::UAE
            && ! StorefrontMarket::isMarketEnabled(StorefrontMarket::UAE)) {
            $query = $request->query();
            unset($query['country']);
            $returnTo = $request->getPathInfo().($query === [] ? '' : '?'.http_build_query($query));

            return redirect()->route('market.selection', [
                'return_to' => $returnTo,
                'disabled_market' => 'AE',
            ]);
        }

        if (StorefrontMarket::isCountryEnabled($queryCountry)) {
            return $next($request);
        }

        $selectedCountry = $request->session()->get(StorefrontMarket::SESSION_KEY);
        if (StorefrontMarket::isCountryEnabled(is_string($selectedCountry) ? $selectedCountry : null)) {
            return $next($request);
        }

        $query = $request->query();
        unset($query['country']);
        $returnTo = $request->getPathInfo().($query === [] ? '' : '?'.http_build_query($query));

        $params = ['return_to' => $returnTo];
        if (StorefrontMarket::marketForCountry(is_string($selectedCountry) ? $selectedCountry : null) === StorefrontMarket::UAE) {
            $params['disabled_market'] = 'AE';
        }

        return redirect()->route('market.selection', $params);
    }

    private function isIndependentRoute(Request $request): bool
    {
        $path = trim($request->path(), '/');
        $routeName = (string) ($request->route()?->getName() ?? '');

        if (in_array($routeName, [
            'market.selection',
            'sitemap',
            'robots',
            'feeds.meta-catalog',
            'paystack.callback',
            'payments.paystack.callback',
            'stripe.checkout.success',
            'social.callback',
            'auth.google.callback',
            'aliexpress.oauth.callback',
            'developer.login',
        ], true)) {
            return true;
        }

        foreach ([
            'api', 'admin', 'livewire', 'horizon', 'telescope', 'webhooks',
            'affiliate', 'affiliate-program',
            'login', 'register', 'logout', 'forgot-password', 'reset-password',
            'account', 'profile', 'verify-email', 'confirm-password', 'orders', 'returns',
            'auth', 'integrations', 'paystack', 'stripe', 'payments', 'market',
            'locale', 'coming-soon', 'media', 'releases', '.well-known',
            'legal', 'contact', 'about', 'faq', 'help', 'support', 'download',
            'search/suggest',
        ] as $prefix) {
            if ($path === $prefix || str_starts_with($path, $prefix.'/')) {
                return true;
            }
        }

        return false;
    }

    private function isSearchCrawler(Request $request): bool
    {
        return preg_match('/googlebot|bingbot|duckduckbot|baiduspider|yandexbot|applebot/i', (string) $request->userAgent()) === 1;
    }
}

<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Session;

class SetUserPreferences
{
    /**
     * Handle an incoming request.
     */
    public function handle(Request $request, Closure $next)
    {
        // Set currency from session or user preferences
        $currency = 'XOF';

        if (auth('customer')->check()) {
            $user = auth('customer')->user();
            $currency = $user->preferred_currency === 'XOF' ? 'XOF' : $currency;

            // Update session if user preference exists
            if (session('user_currency') !== 'XOF') {
                session(['user_currency' => 'XOF']);
            }
        }

        if (session('user_currency') !== 'XOF') {
            session(['user_currency' => 'XOF']);
        }

        // Share currency with all views
        view()->share('current_currency', $currency);

        // Set language from session or user preferences
        $language = session('locale', 'fr');

        if (auth('customer')->check()) {
            $user = auth('customer')->user();
            $language = $user->preferred_language ?? $language;

            // Update session if user preference exists
            if ($user->preferred_language && session('locale') !== $user->preferred_language) {
                session(['locale' => $user->preferred_language]);
            }
        }

        // Markets with their own locales (UAE: ar/en) override the legacy
        // CI resolution without touching the CI session/customer language.
        $marketLocale = app(\App\Services\Markets\MarketSettingsService::class)->resolveLocale(
            \App\Support\StorefrontMarket::currentMarket($request),
            $request
        );
        if ($marketLocale !== null) {
            $language = $marketLocale;
        }

        // Set application locale
        App::setLocale($language);
        view()->share('text_direction', \App\Services\Markets\MarketSettingsService::isRtl($language) ? 'rtl' : 'ltr');

        // Share language with all views
        view()->share('current_language', $language);

        return $next($request);
    }
}

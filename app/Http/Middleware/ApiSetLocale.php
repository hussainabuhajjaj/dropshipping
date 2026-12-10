<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Symfony\Component\HttpFoundation\Response;

class ApiSetLocale
{
    public function handle(Request $request, Closure $next): Response
    {
        $supported = array_filter(array_map('trim', (array) config('services.translation_locales', ['en', 'fr'])));
        $supported = $supported ?: ['en', 'fr'];

        $explicitLocale = $request->header('X-Locale')
            ?? $request->query('locale')
            ?? $request->input('locale');
        $explicitLocale = is_string($explicitLocale) ? strtolower(substr($explicitLocale, 0, 2)) : null;

        $headerLocale = $this->resolveFromHeader($request->header('Accept-Language', ''), $supported);

        $locale = $explicitLocale ?: $headerLocale;

        // Markets with their own locales (UAE: ar/en, default ar).
        $market = \App\Support\StorefrontMarket::currentMarket($request);
        $marketSettings = app(\App\Services\Markets\MarketSettingsService::class);
        $marketLocales = $market !== null ? $marketSettings->supportedLocales($market) : [];
        if ($marketLocales !== []) {
            $supported = $marketLocales;
            $headerLocale = $this->resolveFromHeader($request->header('Accept-Language', ''), $supported);
            $locale = in_array($explicitLocale, $supported, true)
                ? $explicitLocale
                : ($headerLocale ?? $marketSettings->defaultLocale($market));
        }

        if (! in_array($locale, $supported, true)) {
            $locale = config('app.locale', 'en');
        }

        App::setLocale($locale);

        $response = $next($request);

        $customer = $request->hasSession() ? $request->user('customer') : null;
        if ($customer && (! $customer->locale || $customer->locale !== $locale)) {
            $customer->forceFill(['locale' => $locale])->save();
        }

        return $response;
    }

    private function resolveFromHeader(string $header, array $supported): ?string
    {
        if ($header === '') {
            return null;
        }

        $candidates = array_map(static function ($part) {
            $segment = trim($part);
            $segment = explode(';', $segment)[0] ?? '';
            return strtolower($segment);
        }, explode(',', $header));

        foreach ($candidates as $candidate) {
            if ($candidate === '') {
                continue;
            }
            $base = substr($candidate, 0, 2);
            if (in_array($base, $supported, true)) {
                return $base;
            }
        }

        return null;
    }
}

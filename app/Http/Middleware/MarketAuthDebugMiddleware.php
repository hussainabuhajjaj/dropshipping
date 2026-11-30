<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Support\MarketAuthDebug;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class MarketAuthDebugMiddleware
{
    public function handle(Request $request, Closure $next): Response
    {
        if (MarketAuthDebug::enabled()) {
            MarketAuthDebug::requestId($request);

            if ($request->isMethod('post') && preg_match('#^market/([a-z]{2})$#i', $request->path(), $matches)) {
                $referer = parse_url((string) $request->header('Referer', '')) ?: [];
                $cookieNames = array_keys($request->cookies->all());
                sort($cookieNames);

                MarketAuthDebug::log('request_start', $request, [
                    'method' => $request->method(),
                    'path' => '/'.ltrim($request->path(), '/'),
                    'route' => 'market.set',
                    'host' => $request->getHost(),
                    'scheme' => $request->getScheme(),
                    'port' => $request->getPort(),
                    'country_parameter' => strtoupper($matches[1]),
                    'query_country' => $request->query('country'),
                    'authenticated' => null,
                    'user_id' => null,
                    'session_driver' => config('session.driver'),
                    'session_cookie_name' => config('session.cookie'),
                    'has_session_cookie' => $request->cookies->has((string) config('session.cookie')),
                    'cookie_names' => $cookieNames,
                    'has_x_inertia' => $request->hasHeader('X-Inertia'),
                    'has_csrf_header' => $request->hasHeader('X-CSRF-TOKEN'),
                    'has_xsrf_header' => $request->hasHeader('X-XSRF-TOKEN'),
                    'referer_host' => $referer['host'] ?? null,
                    'referer_path' => $referer['path'] ?? null,
                    'auth_state_checked_after_session_start' => false,
                ]);
            }
        }

        $response = $next($request);

        if ($response instanceof Response) {
            MarketAuthDebug::observeResponse($request, $response);
        }

        return $response;
    }
}

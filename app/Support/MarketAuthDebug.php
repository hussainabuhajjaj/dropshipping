<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

final class MarketAuthDebug
{
    private const REQUEST_ID_ATTRIBUTE = 'market_auth_debug_request_id';

    public static function enabled(): bool
    {
        return app()->environment('local');
    }

    public static function requestId(Request $request): string
    {
        $id = $request->attributes->get(self::REQUEST_ID_ATTRIBUTE);

        if (! is_string($id) || $id === '') {
            $id = bin2hex(random_bytes(8));
            $request->attributes->set(self::REQUEST_ID_ATTRIBUTE, $id);
        }

        return $id;
    }

    /** @param array<string, mixed> $fields */
    public static function log(string $event, Request $request, array $fields = []): void
    {
        if (! self::enabled()) {
            return;
        }

        Log::debug('[MARKET_DEBUG] '.$event, [
            'request_id' => self::requestId($request),
            ...$fields,
        ]);
    }

    /** @return array<string, mixed> */
    public static function requestContext(Request $request): array
    {
        if (! self::enabled()) {
            return [];
        }

        $user = $request->user('customer');
        $session = $request->hasSession() ? $request->session() : null;
        $referer = parse_url((string) $request->header('Referer', '')) ?: [];
        $cookieNames = array_keys($request->cookies->all());
        sort($cookieNames);

        return [
            'method' => $request->method(),
            'path' => '/'.ltrim($request->path(), '/'),
            'route' => $request->route()?->getName(),
            'host' => $request->getHost(),
            'scheme' => $request->getScheme(),
            'port' => $request->getPort(),
            'authenticated' => $user !== null,
            'user_id' => $user?->getAuthIdentifier(),
            'session_driver' => config('session.driver'),
            'session_cookie_name' => config('session.cookie'),
            'has_session_cookie' => $request->cookies->has((string) config('session.cookie')),
            'cookie_names' => $cookieNames,
            'has_x_inertia' => $request->hasHeader('X-Inertia'),
            'has_csrf_header' => $request->hasHeader('X-CSRF-TOKEN'),
            'has_xsrf_header' => $request->hasHeader('X-XSRF-TOKEN'),
            'client_request_number' => preg_match('/^\d{1,8}$/', (string) $request->header('X-Market-Debug-Client-Request'))
                ? (int) $request->header('X-Market-Debug-Client-Request')
                : null,
            'referer_host' => $referer['host'] ?? null,
            'referer_path' => $referer['path'] ?? null,
            'query_country' => $request->query('country'),
            'session_has_market' => $session?->has(StorefrontMarket::SESSION_KEY) ?? false,
            'session_market' => $session?->get(StorefrontMarket::SESSION_KEY),
            'session_has_locale' => $session?->has('locale') ?? false,
            'session_key_names' => $session ? array_keys($session->all()) : [],
        ];
    }

    public static function locationPath(?string $url): ?string
    {
        if ($url === null || $url === '') {
            return null;
        }

        $path = parse_url($url, PHP_URL_PATH);

        return is_string($path) ? $path : null;
    }

    public static function observeResponse(Request $request, Response $response): void
    {
        if (! self::enabled()) {
            return;
        }

        $response->headers->set('X-Market-Debug-Id', self::requestId($request));

        if ($response->getStatusCode() === Response::HTTP_CONFLICT) {
            self::log('response_409', $request, [
                ...self::requestContext($request),
                'response_class' => $response::class,
                'exception_class_if_any' => $request->attributes->get('market_debug_exception_class'),
                'has_inertia_location' => $response->headers->has('X-Inertia-Location'),
                'reason' => $request->attributes->get('market_debug_409_reason', 'laravel_response_409'),
            ]);
        }
    }
}

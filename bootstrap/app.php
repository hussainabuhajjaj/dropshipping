<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use App\Providers\AppServiceProvider;
use App\Providers\ApiServiceProvider;
use App\Providers\Filament\AdminPanelProvider;
use App\Providers\AuthServiceProvider;
use App\Providers\BroadcastServiceProvider;
use App\Providers\EventServiceProvider;
use App\Providers\HorizonServiceProvider;
use App\Providers\QueueServiceProvider;
use App\Providers\Filament\AffiliatePanelProvider;

// The page to reload after an Inertia error (CSRF expiry, 4xx, etc.).
// Prefers the referring storefront page and never a GET-hostile API URL.
$safePrevious = static function (): string {
    $target = url()->previous('/');

    if ($target === url()->current() || str_starts_with((string) $target, url('/api/'))) {
        $target = url('/');
    }

    return $target;
};

return Application::configure(basePath: dirname(__DIR__))
        ->withProviders([
        AppServiceProvider::class,
        ApiServiceProvider::class,
        AdminPanelProvider::class,
        AuthServiceProvider::class,
        BroadcastServiceProvider::class,
        EventServiceProvider::class,
        HorizonServiceProvider::class,
        QueueServiceProvider::class,
        \App\Providers\Filament\AffiliatePanelProvider::class,
    ])
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->prepend(\App\Http\Middleware\MarketAuthDebugMiddleware::class);

        $middleware->validateCsrfTokens(except: [
            'webhooks/cj',
            'webhooks/cj/order-status',
            'webhooks/payments/*',
            'webhooks/paystack',
            'paystack/webhook',
            'stripe/webhook',
        ]);

        $middleware->web(append: [
            \App\Http\Middleware\ResolveStorefrontMarket::class,
            \App\Http\Middleware\RequireStorefrontMarketSelection::class,
            \App\Http\Middleware\TrackStorefrontVisit::class,
            \App\Http\Middleware\CheckStorefrontComingSoon::class,
            \App\Http\Middleware\SetLocale::class,
            \App\Http\Middleware\ResolveAffiliateReferral::class,
            \App\Http\Middleware\SetUserPreferences::class,
            \App\Http\Middleware\HandleInertiaRequests::class,
            \Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets::class,
        ]);

        $middleware->group('admin', [
            \App\Http\Middleware\AdminCurrencyMiddleware::class,
        ]);

        $middleware->api(append: [
            \App\Http\Middleware\ResolveStorefrontMarket::class,
            \App\Http\Middleware\ApiSetLocale::class,
            \Illuminate\Routing\Middleware\ThrottleRequests::class.':api',
            \App\Http\Middleware\ResponseCompression::class,
        ]);

        $middleware->alias([
            'mobile.email.verified' => \App\Http\Middleware\EnsureMobileEmailVerified::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) use ($safePrevious): void {
        $exceptions->render(function (\Illuminate\Auth\AuthenticationException $exception, $request) {
            if ($request->is('api/mobile/*')) {
                return response()->json([
                    'success' => false,
                    'message' => 'Unauthenticated.',
                    'errors' => null,
                ], 401);
            }
        });

        $exceptions->render(function (\Illuminate\Auth\Access\AuthorizationException $exception, $request) {
            if ($request->is('api/mobile/*')) {
                return response()->json([
                    'success' => false,
                    'message' => 'Forbidden.',
                    'errors' => null,
                ], 403);
            }
        });

        $exceptions->render(function (\Illuminate\Database\Eloquent\ModelNotFoundException $exception, $request) {
            if ($request->is('api/mobile/*')) {
                return response()->json([
                    'success' => false,
                    'message' => 'Resource not found',
                    'errors' => null,
                ], 404);
            }
        });

        $exceptions->render(function (\Symfony\Component\HttpKernel\Exception\NotFoundHttpException $exception, $request) {
            if ($request->is('api/mobile/*')) {
                return response()->json([
                    'success' => false,
                    'message' => 'Resource not found',
                    'errors' => null,
                ], 404);
            }
        });

        $exceptions->render(function (\Illuminate\Validation\ValidationException $exception, $request) {
            if ($request->is('api/mobile/*')) {
                return response()->json([
                    'success' => false,
                    'message' => $exception->getMessage() ?: 'Validation failed',
                    'errors' => $exception->errors(),
                ], $exception->status);
            }
        });

        // Catch-all for Inertia requests: redirect back instead of returning raw JSON
        $exceptions->render(function (\Throwable $e, $request) use ($safePrevious) {
            if ($request->header('X-Inertia')) {
                \Illuminate\Support\Facades\Log::warning('Inertia request exception', [
                    'url' => $request->fullUrl(),
                    'error' => $e->getMessage(),
                    'class' => get_class($e),
                ]);

                if ($e instanceof \Symfony\Component\HttpKernel\Exception\HttpExceptionInterface) {
                    $status = $e->getStatusCode();

                    if ($status === 404) {
                        return redirect()->to('/');
                    }

                    if ($status === 405) {
                        return null;
                    }

                    if (in_array($status, [403], true)) {
                        return redirect()->back()->withErrors(['error' => $e->getMessage() ?: 'Forbidden']);
                    }

                    if ($status === 419) {
                        $request->attributes->set('market_debug_409_reason', 'http_419_to_inertia_location');
                        $request->attributes->set('market_debug_exception_class', get_class($e));
                        $previous = $safePrevious();
                        \App\Support\MarketAuthDebug::log('csrf_failure', $request, [
                            ...\App\Support\MarketAuthDebug::requestContext($request),
                            'safe_previous_path' => \App\Support\MarketAuthDebug::locationPath($previous),
                            'response_status' => 409,
                        ]);
                        \App\Support\MarketAuthDebug::log('inertia_location', $request, [
                            'location_path' => \App\Support\MarketAuthDebug::locationPath($previous),
                            'authenticated' => $request->user('customer') !== null,
                            'user_id' => $request->user('customer')?->getAuthIdentifier(),
                        ]);

                        return \Inertia\Inertia::location($previous);
                    }
                }

                if ($e instanceof \Illuminate\Session\TokenMismatchException) {
                    $request->attributes->set('market_debug_409_reason', 'token_mismatch_to_inertia_location');
                    $request->attributes->set('market_debug_exception_class', get_class($e));
                    $previous = $safePrevious();
                    \App\Support\MarketAuthDebug::log('csrf_failure', $request, [
                        ...\App\Support\MarketAuthDebug::requestContext($request),
                        'safe_previous_path' => \App\Support\MarketAuthDebug::locationPath($previous),
                        'response_status' => 409,
                    ]);
                    \App\Support\MarketAuthDebug::log('inertia_location', $request, [
                        'location_path' => \App\Support\MarketAuthDebug::locationPath($previous),
                        'authenticated' => $request->user('customer') !== null,
                        'user_id' => $request->user('customer')?->getAuthIdentifier(),
                    ]);

                    return \Inertia\Inertia::location($previous);
                }

                return redirect()->back()->withErrors(['error' => 'An unexpected error occurred. Please try again.']);
            }
        });
    })->create();

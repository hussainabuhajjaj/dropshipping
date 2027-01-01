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
    // EventServiceProvider lists every listener; finding them automatically as well sent each email twice.
    ->withEvents(discover: false)
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->validateCsrfTokens(except: [
            'webhooks/cj',
            'webhooks/cj/order-status',
            'webhooks/payments/*',
            'webhooks/paystack',
            'paystack/webhook',
            'stripe/webhook',
            // Apple returns sign-ins as a cross-site form POST, which cannot carry our CSRF token.
            'auth/apple/callback',
        ]);

        $middleware->web(append: [
            \App\Http\Middleware\ResolveStorefrontMarket::class,
            \App\Http\Middleware\ResolveAffiliateReferral::class,
            \App\Http\Middleware\CheckStorefrontComingSoon::class,
            \App\Http\Middleware\RequireStorefrontMarketSelection::class,
            \App\Http\Middleware\TrackStorefrontVisit::class,
            \App\Http\Middleware\SetLocale::class,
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

        // Resolve the market before route-model binding so {product} lookups
        // are market-scoped (a direct URL to a hidden product must 404).
        $middleware->prependToPriorityList(
            before: \Illuminate\Routing\Middleware\SubstituteBindings::class,
            prepend: \App\Http\Middleware\ResolveStorefrontMarket::class,
        );

        $middleware->alias([
            'mobile.email.verified' => \App\Http\Middleware\EnsureMobileEmailVerified::class,
            'mobile.guest.checkout' => \App\Http\Middleware\AllowUaeGuestCheckout::class,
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
                        return \Inertia\Inertia::location($safePrevious());
                    }
                }

                if ($e instanceof \Illuminate\Session\TokenMismatchException) {
                    return \Inertia\Inertia::location($safePrevious());
                }

                return redirect()->back()->withErrors(['error' => 'An unexpected error occurred. Please try again.']);
            }
        });
    })->create();

<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Support\StorefrontMarket;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * App checkout for signed-in customers and, in the UAE only, for guests holding a cart token.
 * An expired login is refused, so a customer never places a guest order by accident.
 */
class AllowUaeGuestCheckout
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->user()) {
            return app(EnsureMobileEmailVerified::class)->handle($request, $next);
        }

        $hasCart = trim((string) $request->header('X-Guest-Token', '')) !== '';

        if ($request->bearerToken() || ! $hasCart || ! StorefrontMarket::guestCheckoutAllowed(StorefrontMarket::UAE)) {
            return response()->json(['message' => 'You must log in first to continue shopping.'], 401);
        }

        return $next($request);
    }
}

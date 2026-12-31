<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Public app routes (cart, coupons, WhatsApp orders) also serve signed-in shoppers.
 * Without this, $request->user() ignores their token there and they get a guest cart.
 */
class RecogniseMobileCustomer
{
    public function handle(Request $request, Closure $next): Response
    {
        Auth::shouldUse('sanctum');

        return $next($request);
    }
}

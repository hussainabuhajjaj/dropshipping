<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginRequest;
use App\Models\Cart;
use App\Support\MarketAuthDebug;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;
use Inertia\Response;

class AuthenticatedSessionController extends Controller
{
    /**
     * Display the login view.
     */
    public function create(): Response
    {
        return Inertia::render('Auth/Login', [
            'canResetPassword' => Route::has('password.request'),
            'status' => session('status'),
        ]);
    }

    /**
     * Handle an incoming authentication request.
     */
    public function store(LoginRequest $request): RedirectResponse
    {
        MarketAuthDebug::log('login_request', $request, [
            'host' => $request->getHost(),
            'path' => '/'.ltrim($request->path(), '/'),
            'authenticated_before' => $request->user('customer') !== null,
        ]);
        $session_id = session()->id();

        try {
            $request->authenticate();
        } catch (\Throwable $exception) {
            MarketAuthDebug::log('login_failure', $request, [
                'status' => $exception instanceof \Illuminate\Validation\ValidationException ? 422 : 500,
                'host' => $request->getHost(),
                'path' => '/'.ltrim($request->path(), '/'),
                'exception_class' => $exception::class,
            ]);

            throw $exception;
        }

        $request->session()->regenerate();
        MarketAuthDebug::log('login_success', $request, [
            'authenticated' => $request->user('customer') !== null,
            'user_id' => $request->user('customer')?->getAuthIdentifier(),
            'host' => $request->getHost(),
            'path' => '/'.ltrim($request->path(), '/'),
            'market' => \App\Support\StorefrontMarket::resolveStorefrontState($request)['market'],
            'session_has_market' => $request->session()->has(\App\Support\StorefrontMarket::SESSION_KEY),
            'session_id_changed' => $session_id !== $request->session()->getId(),
        ]);

        Cart::mergeCartAfterLogin($session_id);

        $redirectUrl = $request->query('redirect');

        return $redirectUrl
            ? redirect($redirectUrl)
            : redirect()->intended(route('account.index', absolute: false));
    }

    /**
     * Destroy an authenticated session.
     */
    public function destroy(Request $request): RedirectResponse
    {
        Auth::guard('customer')->logout();

        $request->session()->invalidate();

        $request->session()->regenerateToken();

        return redirect('/');
    }
}

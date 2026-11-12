<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\Customer;
use App\Support\StorefrontMarket;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class PublicApiSessionIsolationTest extends TestCase
{
    use RefreshDatabase;

    /**
     * A public, stateless API route must NOT emit a session cookie.
     *
     * The session cookie on the response is what lets a background API request
     * (still in flight while login regenerates the session) overwrite the
     * browser's authenticated session cookie — the root cause of the
     * intermittent logout.
     */
    public function test_public_api_does_not_emit_session_cookie(): void
    {
        foreach (['/api/currency-settings', '/api/storefront/categories'] as $uri) {
            $response = $this->getJson($uri);

            $response->assertOk();

            $sessionCookie = collect($response->headers->getCookies())
                ->first(fn ($cookie) => $cookie->getName() === (string) config('session.cookie'));

            $this->assertNull(
                $sessionCookie,
                "Public stateless API route {$uri} must not emit a session cookie."
            );
        }
    }

    public function test_authenticated_customer_remains_authenticated_after_public_api(): void
    {
        $customer = Customer::factory()->create();

        $this->actingAs($customer, 'customer');

        $this->assertTrue(auth('customer')->check());

        $this->getJson('/api/currency-settings')->assertOk();
        $this->getJson('/api/storefront/categories')->assertOk();

        $this->assertTrue(auth('customer')->check(), 'Public API requests must not clear the customer session.');
        $this->assertSame($customer->id, auth('customer')->id());
    }

    public function test_login_followed_by_public_api_keeps_authentication(): void
    {
        $customer = Customer::factory()->create([
            'email' => 'login-test@example.com',
            'password' => Hash::make('secret-password'),
            'email_verified_at' => now(),
        ]);

        $this->post('/login', [
            'email' => 'login-test@example.com',
            'password' => 'secret-password',
        ])->assertRedirect();

        $this->assertAuthenticatedAs($customer, 'customer');

        $this->getJson('/api/currency-settings')->assertOk();
        $this->getJson('/api/storefront/categories')->assertOk();

        $this->assertAuthenticatedAs($customer, 'customer');
    }

    public function test_market_resolution_is_session_independent(): void
    {
        config(['markets.uae_enabled' => true]);

        $withCountry = \Illuminate\Http\Request::create('/api/currency-settings?country=AE');
        $state = \App\Support\StorefrontMarket::resolveStorefrontState($withCountry);
        $this->assertSame('AE', $state['country']);
        $this->assertSame('uae', $state['market']);
        $this->assertSame('AED', $state['currency']);

        $withoutCountry = \Illuminate\Http\Request::create('/api/currency-settings');
        $state = \App\Support\StorefrontMarket::resolveStorefrontState($withoutCountry);
        // Without a session and without ?country=, market must NOT silently become CI.
        $this->assertNull($state['market']);
        $this->assertTrue($state['selection_required']);
    }
}

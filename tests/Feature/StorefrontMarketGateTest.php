<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Common\Models\Address;
use App\Http\Middleware\TrackStorefrontVisit;
use App\Models\Customer;
use App\Support\StorefrontMarket;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class StorefrontMarketGateTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(TrackStorefrontVisit::class);
        $this->withoutVite();
    }

    public function test_first_visit_redirects_to_dedicated_selection_and_preserves_safe_return_path(): void
    {
        $this->get('/products?sort=price_asc&country=FR')
            ->assertRedirect(route('market.selection', [
                'return_to' => '/products?sort=price_asc',
            ]));

        $this->get('/market/select?return_to=%2Fproducts%3Fsort%3Dprice_asc')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Market/Select')
                ->where('returnTo', '/products?sort=price_asc')
                ->has('markets', 1)
                ->where('markets.0.id', 'ci'));
    }

    public function test_confirming_ci_or_uae_persists_market_and_opens_storefront_in_that_currency(): void
    {
        $this->post('/market/CI', ['return_to' => '/products'], ['X-Inertia' => 'true'])
            ->assertRedirect('/products');

        $this->get('/products')->assertInertia(fn (Assert $page) => $page
            ->where('market.country', 'CI')
            ->where('market.id', 'ci')
            ->where('market.currency', 'XOF')
            ->where('market.selection_required', false));
    }

    public function test_uae_is_hidden_and_manual_selection_is_rejected_until_enabled(): void
    {
        $this->get('/market/select')->assertInertia(fn (Assert $page) => $page
            ->has('markets', 1)
            ->where('markets.0.id', 'ci'));

        $this->postJson('/market/AE')
            ->assertStatus(422)
            ->assertJsonPath('code', 'market_disabled');

        $this->get('/products?country=AE')
            ->assertRedirect(route('market.selection', [
                'return_to' => '/products',
                'disabled_market' => 'AE',
            ]));

        config(['markets.uae_enabled' => true]);
        $this->postJson('/market/AE')
            ->assertOk()
            ->assertJsonPath('currency', 'AED');

        $this->withSession([StorefrontMarket::SESSION_KEY => 'AE']);
        config(['markets.uae_enabled' => false]);
        $this->get('/products')->assertRedirect(route('market.selection', [
            'return_to' => '/products',
            'disabled_market' => 'AE',
        ]));
    }

    public function test_returning_visitor_skips_selection_and_unknown_market_does_not_default_to_ci(): void
    {
        config(['markets.uae_enabled' => true]);
        $this->postJson('/market/AE')->assertOk();
        $this->get('/products')->assertOk();

        $this->withSession([StorefrontMarket::SESSION_KEY => 'FR'])
            ->get('/products')
            ->assertRedirect(route('market.selection', ['return_to' => '/products']));
    }

    public function test_market_switch_does_not_change_saved_shipping_address(): void
    {
        config(['markets.uae_enabled' => true]);
        $customer = Customer::factory()->create();
        $address = Address::factory()->create([
            'customer_id' => $customer->id,
            'country' => 'CI',
        ]);

        $this->actingAs($customer, 'customer')
            ->postJson('/market/AE')
            ->assertOk();

        $this->assertSame('CI', $address->fresh()->country);
    }

    public function test_api_auth_admin_and_payment_callback_routes_bypass_storefront_gate(): void
    {
        config([
            'services.paystack.secret_key' => 'sk_test_local',
            'services.paystack.public_key' => 'pk_test_local',
        ]);

        $this->get('/api/mobile/v1/collections/not-a-real-collection')
            ->assertNotFound();

        $this->get('/login')->assertOk();
        $this->get('/admin/login')->assertStatus(200);
        $this->get('/paystack/callback')->assertRedirect();
    }

    public function test_search_crawlers_and_legal_pages_can_access_content_without_selection(): void
    {
        $this->withHeaders(['User-Agent' => 'Googlebot'])
            ->get('/products')
            ->assertOk();

        $this->get('/legal/privacy-policy')->assertOk();
    }

    public function test_authenticated_account_and_verification_routes_are_not_market_gated(): void
    {
        $customer = Customer::factory()->create();

        $this->actingAs($customer, 'customer')
            ->get('/verify-email')
            ->assertOk();

        $this->actingAs($customer, 'customer')
            ->get('/profile')
            ->assertRedirect(route('verification.notice', absolute: false));
    }
}

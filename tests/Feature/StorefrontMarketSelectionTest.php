<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Http\Middleware\TrackStorefrontVisit;
use App\Models\Customer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class StorefrontMarketSelectionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware(TrackStorefrontVisit::class);
        config(['markets.uae_enabled' => true]);
    }

    public function test_selected_market_persists_across_pages_and_beats_auto_detection(): void
    {
        $this->postJson('/market/AE')->assertOk()
            ->assertJsonPath('country', 'AE')
            ->assertJsonPath('market', 'uae')
            ->assertJsonPath('currency', 'AED');

        $this->get('/products')->assertInertia(fn ($page) => $page
            ->where('market.country', 'AE')
            ->where('market.id', 'uae')
            ->where('market.currency', 'AED'));

        $this->get('/products?country=CI')->assertOk();

        $this->get('/products')->assertInertia(fn ($page) => $page
            ->where('market.country', 'AE')
            ->where('market.id', 'uae')
            ->where('market.currency', 'AED'));
    }

    public function test_selecting_ci_replaces_previous_uae_selection_across_pages(): void
    {
        $this->postJson('/market/AE')->assertOk();
        $this->postJson('/market/CI')->assertOk()
            ->assertJsonPath('country', 'CI')
            ->assertJsonPath('market', 'ci')
            ->assertJsonPath('currency', 'XOF');

        $this->get('/products')->assertInertia(fn ($page) => $page
            ->where('market.country', 'CI')
            ->where('market.id', 'ci')
            ->where('market.currency', 'XOF'));
    }

    public function test_inertia_market_change_returns_to_the_current_page_without_stale_country_query(): void
    {
        $this->post('/market/AE', [
            'return_to' => '/products?country=CI&sort=price_asc',
        ], [
            'X-Inertia' => 'true',
        ])->assertRedirect('/products?sort=price_asc');

        $this->get('/products?sort=price_asc')->assertInertia(fn ($page) => $page
            ->where('market.country', 'AE')
            ->where('market.id', 'uae')
            ->where('market.currency', 'AED'));
    }

    public function test_market_change_rejects_external_return_paths(): void
    {
        $this->from('/products?sort=price_asc')
            ->post('/market/AE', ['return_to' => '//outside.example/path'], [
                'X-Inertia' => 'true',
            ])
            ->assertRedirect('/products?sort=price_asc');
    }

    public function test_authenticated_customer_remains_authenticated_when_switching_both_markets(): void
    {
        $customer = Customer::factory()->create();
        $this->actingAs($customer, 'customer');

        $this->postJson('/market/AE')->assertOk();
        $this->assertAuthenticatedAs($customer, 'customer');
        $this->get('/products')->assertOk();
        $this->assertAuthenticatedAs($customer, 'customer');

        $this->postJson('/market/CI')->assertOk();
        $this->assertAuthenticatedAs($customer, 'customer');
        $this->get('/products')->assertOk();
        $this->assertAuthenticatedAs($customer, 'customer');
    }

    public function test_homepage_market_prices_are_not_reused_across_market_cache_entries(): void
    {
        Cache::flush();

        $this->get('/?country=CI')->assertInertia(fn (Assert $page) => $page
            ->where('market.currency', 'XOF')
            ->where('currency', 'XOF'));

        $this->get('/?country=AE')->assertInertia(fn (Assert $page) => $page
            ->where('market.currency', 'AED')
            ->where('currency', 'AED'));
    }
}

<?php

namespace Tests\Feature\Api\Mobile\V1;

use App\Models\Customer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PreferencesTest extends TestCase
{
    use RefreshDatabase;

    public function test_preferences_lookups_returns_lists(): void
    {
        config(['markets.uae_enabled' => false]);
        $response = $this->getJson('/api/mobile/v1/preferences/lookups');

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonStructure([
                'data' => ['countries', 'currencies', 'markets', 'sizes', 'languages'],
            ])
            ->assertJsonPath('data.markets.0.id', 'ci')
            ->assertJsonPath('data.markets.0.currency', 'XOF')
            ->assertJsonCount(1, 'data.markets')
            ->assertJsonPath('data.currencies', ['XOF']);
    }

    public function test_preferences_lookups_advertises_uae_only_when_visibility_is_enabled(): void
    {
        config(['markets.uae_enabled' => true]);

        $this->getJson('/api/mobile/v1/preferences/lookups')
            ->assertOk()
            ->assertJsonPath('data.markets.1.id', 'uae')
            ->assertJsonPath('data.markets.1.currency', 'AED');
    }

    public function test_customer_cannot_store_uae_country_or_currency_while_market_is_hidden(): void
    {
        config(['markets.uae_enabled' => false]);
        $customer = Customer::factory()->create(['email_verified_at' => now()]);
        Sanctum::actingAs($customer);

        $this->patchJson('/api/mobile/v1/preferences', ['country' => 'AE'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'market_disabled');

        $this->patchJson('/api/mobile/v1/preferences', ['currency' => 'AED'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('currency');
    }

    public function test_preferences_get_and_update(): void
    {
        config(['markets.uae_enabled' => true]);
        $customer = Customer::factory()->create(['email_verified_at' => now()]);
        Sanctum::actingAs($customer);

        $get = $this->getJson('/api/mobile/v1/preferences');
        $get->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonStructure([
                'data' => ['country', 'currency', 'size', 'language', 'notifications'],
            ]);

        $update = $this->patchJson('/api/mobile/v1/preferences', [
            'country' => 'France',
            'currency' => 'AED',
            'size' => 'EU',
            'language' => 'French',
            'notifications' => [
                'push' => true,
                'email' => false,
                'sms' => true,
            ],
        ]);

        $update->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.country', 'France')
            ->assertJsonPath('data.currency', 'AED')
            ->assertJsonPath('data.notifications.push', true);
    }
}

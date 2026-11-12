<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Common\Models\Address;
use App\Http\Middleware\TrackStorefrontVisit;
use App\Models\Customer;
use App\Services\Checkout\CheckoutDestinationResolver;
use App\Services\Currency\MarketMoneyService;
use App\Support\StorefrontMarket;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Tests\TestCase;

class AuthenticatedCheckoutAddressTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware(TrackStorefrontVisit::class);
    }

    public function test_blank_address_defaults_to_ci_and_explicit_ci_or_ae_is_preserved(): void
    {
        $customer = Customer::factory()->create(['email_verified_at' => now()]);
        $this->actingAs($customer, 'customer');

        foreach ([
            ['submitted' => null, 'expected' => 'CI'],
            ['submitted' => 'CI', 'expected' => 'CI'],
            ['submitted' => 'AE', 'expected' => 'AE'],
        ] as $case) {
            $expectedCountry = $case['expected'];
            $payload = [
                'name' => 'Address '.$expectedCountry,
                'line1' => 'Street '.$expectedCountry,
                'city' => 'City',
            ];

            if ($case['submitted'] !== null) {
                $payload['country'] = $case['submitted'];
            }

            $this->post('/account/addresses', $payload)->assertRedirect();

            $this->assertDatabaseHas('addresses', [
                'customer_id' => $customer->id,
                'line1' => 'Street '.$expectedCountry,
                'country' => $expectedCountry,
            ]);
        }

        $this->assertDatabaseCount('addresses', 3);
    }

    public function test_editing_ci_address_to_ae_persists_after_reload(): void
    {
        $customer = Customer::factory()->create(['email_verified_at' => now()]);
        $address = Address::factory()->create([
            'customer_id' => $customer->id,
            'country' => 'CI',
        ]);

        $this->actingAs($customer, 'customer')
            ->put('/account/addresses/'.$address->id, ['country' => 'AE'])
            ->assertRedirect();

        $this->assertSame('AE', $address->fresh()->country);

        $this->withSession([StorefrontMarket::SESSION_KEY => 'CI'])
            ->get('/account/addresses')->assertInertia(fn ($page) => $page
            ->component('Account/Addresses')
            ->where('addresses.0.country', 'AE'));
    }

    public function test_saved_address_country_overrides_query_and_submitted_country(): void
    {
        $customer = Customer::factory()->create();
        $resolver = app(CheckoutDestinationResolver::class);
        $money = app(MarketMoneyService::class);

        foreach ([
            ['country' => 'AE', 'query' => 'CI', 'submitted' => 'CI', 'market' => 'uae', 'currency' => 'AED'],
            ['country' => 'CI', 'query' => 'AE', 'submitted' => 'AE', 'market' => 'ci', 'currency' => 'XOF'],
        ] as $case) {
            $address = Address::factory()->create([
                'customer_id' => $customer->id,
                'country' => $case['country'],
            ]);
            $request = Request::create(
                '/pay/cart/quote?country='.$case['query'],
                'POST',
                ['address_id' => $address->id, 'country' => $case['submitted']]
            );

            $destination = $resolver->resolve($request, $customer);
            $market = StorefrontMarket::marketForCountryOrFail($destination['country']);

            $this->assertSame($case['country'], $destination['country']);
            $this->assertSame($case['market'], $market);
            $this->assertSame($case['currency'], $money->currencyForMarket($market));
        }
    }
}

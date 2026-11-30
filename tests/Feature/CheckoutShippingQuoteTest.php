<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CheckoutShippingQuoteTest extends TestCase
{
    use RefreshDatabase;

    /** @test */
    public function legacy_stripe_express_intent_is_rejected_in_favor_of_hosted_checkout()
    {
        $this->withSession(['cart' => [['product_id' => 1, 'quantity' => 1, 'price' => 10, 'currency' => 'USD']]]);

        $response = $this->postJson(route('express-checkout.payment-intent'), [
            'provider' => 'stripe',
            'shipping_address' => [
                'name' => 'Test Customer',
                'line1' => '1 Test Street',
                'city' => 'Abidjan',
                'country' => 'CI',
            ],
        ]);

        $response->assertStatus(410)
            ->assertJsonPath('error', 'Express checkout is unavailable; use the authoritative checkout payment flow.');
    }
}

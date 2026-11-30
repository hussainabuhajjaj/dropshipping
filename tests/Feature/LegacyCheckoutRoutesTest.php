<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LegacyCheckoutRoutesTest extends TestCase
{
    use RefreshDatabase;

    public function test_legacy_order_and_express_routes_cannot_create_payments_outside_authoritative_flow(): void
    {
        $requests = [
            '/checkout',
            '/pay/cart/checkout',
            '/pay/cart/1/checkout',
            '/express-checkout/payment-intent',
            '/express-checkout/complete',
        ];

        foreach ($requests as $path) {
            $this->postJson($path, [
                'payment_method' => 'card',
                'provider' => 'paystack',
                'payment_intent_id' => 'pi_client_supplied',
                'reference' => 'pstk_client_supplied',
                'grand_total' => 1,
                'currency' => 'AED',
                'market' => 'uae',
                'country' => 'AE',
            ])->assertStatus(410);
        }

        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('payments', 0);
    }
}

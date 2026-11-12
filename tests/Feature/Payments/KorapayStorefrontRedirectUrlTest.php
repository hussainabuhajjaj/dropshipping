<?php

declare(strict_types=1);

namespace Tests\Feature\Payments;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class KorapayStorefrontRedirectUrlTest extends TestCase
{
    use RefreshDatabase;

    public function test_legacy_korapay_checkout_route_is_removed_in_favor_of_authoritative_flow(): void
    {
        $this->postJson('/pay/cart/checkout', [
            'country' => 'CI',
            'currency' => 'XOF',
            'grand_total' => 1,
            'provider' => 'korapay',
        ])->assertStatus(410);

        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('payments', 0);
    }
}

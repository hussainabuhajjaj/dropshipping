<?php

declare(strict_types=1);

namespace Tests\Feature;

use Tests\TestCase;

/**
 * Storefront delivery copy (cart, checkout, confirmation, FAQ, shipping policy)
 * is built from config('markets.markets.<id>.delivery').
 */
class MarketDeliveryConfigTest extends TestCase
{
    public function test_every_market_defines_delivery_facts(): void
    {
        foreach ((array) config('markets.markets') as $id => $market) {
            $delivery = $market['delivery'] ?? null;

            $this->assertIsArray($delivery, "Market {$id} has no delivery block");
            $this->assertNotEmpty($delivery['region'] ?? null, "Market {$id} has no delivery region");
            $this->assertArrayHasKey('dispatch_window', $delivery);
            $this->assertArrayHasKey('delivery_window', $delivery);
            $this->assertIsBool($delivery['customs'] ?? null, "Market {$id} customs flag must be boolean");
        }
    }

    public function test_ci_keeps_its_existing_delivery_promise(): void
    {
        $this->assertSame("Côte d'Ivoire", config('markets.markets.ci.delivery.region'));
        $this->assertSame('24-48 hours', config('markets.markets.ci.delivery.dispatch_window'));
        $this->assertSame('7 to 30 business days', config('markets.markets.ci.delivery.delivery_window'));
        $this->assertTrue(config('markets.markets.ci.delivery.customs'));
    }

    public function test_uae_promises_no_delivery_time_until_configured(): void
    {
        // No UAE supplier has confirmed timings yet, so nothing is promised by default.
        $this->assertSame('the UAE', config('markets.markets.uae.delivery.region'));
        $this->assertEmpty(config('markets.markets.uae.delivery.dispatch_window'));
        $this->assertEmpty(config('markets.markets.uae.delivery.delivery_window'));
        $this->assertFalse(config('markets.markets.uae.delivery.customs'));
    }

    public function test_inertia_shares_the_chosen_market_delivery_block(): void
    {
        $source = (string) file_get_contents(app_path('Http/Middleware/HandleInertiaRequests.php'));

        $this->assertStringContainsString("'markets.markets.'.\$state['market'].'.delivery'", $source);
    }
}

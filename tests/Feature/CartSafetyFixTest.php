<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Fulfillment\Services\CJFreightService;
use App\Domain\Fulfillment\Models\FulfillmentProvider;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Promotion;
use App\Services\Checkout\CheckoutQuoteException;
use App\Services\Checkout\CheckoutQuoteService;
use App\Services\Analytics\VisitTrackingService;
use App\Support\StorefrontMarket;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class CartSafetyFixTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['currency.rates.USD_XOF' => 600, 'currency.rates.USD_AED' => 3.6725]);
        $this->withoutVite();
    }

    public function test_valid_ci_cart_preserves_lines_and_presents_xof_totals(): void
    {
        [$cart, $visitorId, $item] = $this->createCartItem('CI', ['price' => 20]);

        $this->cartPage($visitorId, 'CI')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('currency', 'XOF')
            ->where('lines.0.id', $item->id)
            ->where('lines.0.quantity', 2)
            ->where('lines.0.variant_id', $item->variant_id)
            ->where('lines.0.price', 12000)
            ->where('subtotal', 24000)
            ->where('shipping', 0)
            ->where('checkout_available', true)
            ->where('price_unavailable', false)
            ->where('shipping_unavailable', false));

        $this->assertDatabaseHas('cart_items', [
            'id' => $item->id,
            'cart_id' => $cart->id,
            'quantity' => 2,
            'variant_id' => $item->variant_id,
        ]);
    }

    public function test_cart_with_unavailable_item_preserves_the_item_and_withholds_all_totals(): void
    {
        [$cart, $visitorId, $item] = $this->createCartItem('CI', [
            'without_variant' => true,
            'product_selling_price' => null,
            'product_cost_price' => null,
            'variant_cost_price' => null,
        ]);

        $this->cartPage($visitorId, 'CI')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('lines.0.id', $item->id)
            ->where('lines.0.quantity', 2)
            ->where('lines.0.variant_id', $item->variant_id)
            ->where('lines.0.price', null)
            ->where('lines.0.price_unavailable', true)
            ->where('price_unavailable', true)
            ->where('subtotal', null)
            ->where('shipping', null)
            ->where('estimated_total', null)
            ->where('checkout_available', false));

        $this->assertDatabaseHas('cart_items', ['id' => $item->id, 'cart_id' => $cart->id, 'quantity' => 2]);
    }

    public function test_mixed_cart_keeps_available_and_unavailable_lines_without_partial_totals(): void
    {
        [$cart, $visitorId, $available] = $this->createCartItem('CI', ['price' => 20]);
        [, , , $unavailable] = $this->addCartItem($cart, [
            'without_variant' => true,
            'product_selling_price' => null,
            'product_cost_price' => null,
            'variant_cost_price' => null,
        ]);

        $this->cartPage($visitorId, 'CI')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->has('lines', 2)
            ->where('lines.0.id', $available->id)
            ->where('lines.0.price', 12000)
            ->where('lines.1.id', $unavailable->id)
            ->where('lines.1.price', null)
            ->where('lines.1.price_unavailable', true)
            ->where('subtotal', null)
            ->where('estimated_total', null)
            ->where('checkout_available', false));

        $this->assertDatabaseCount('cart_items', 2);
    }

    public function test_unavailable_uae_shipping_is_not_presented_as_zero_or_checkout_ready(): void
    {
        config(['markets.uae_enabled' => true]);
        $provider = FulfillmentProvider::query()->create([
            'name' => 'CJ test provider',
            'code' => 'cj-cart-safety-test',
            'type' => 'cj',
            'driver_class' => 'test',
        ]);
        [$cart, $visitorId] = $this->createCartItem('AE', [
            'price' => 20,
            'provider_id' => $provider->id,
            'metadata' => ['cj_vid' => 'TEST-VID'],
            'product_cost_price' => 10,
            'pricing_meta' => [
                'weight_kg' => 1,
                'cj_shipping' => 2,
                'margin_used' => 0.45,
                'category_multiplier' => 1.2,
            ],
        ]);
        $freight = \Mockery::mock(CJFreightService::class);
        $freight->shouldReceive('quote')->once()->andReturn([]);
        $this->app->instance(CJFreightService::class, $freight);

        $this->cartPage($visitorId, 'AE')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('currency', 'AED')
            ->where('shipping', null)
            ->where('estimated_total', null)
            ->where('shipping_unavailable', true)
            ->where('checkout_available', false));

        $this->assertDatabaseHas('cart_items', ['cart_id' => $cart->id, 'quantity' => 2]);
    }

    public function test_authoritative_checkout_quote_rejects_unavailable_item_price(): void
    {
        [$cart] = $this->createCartItem('CI', [
            'without_variant' => true,
            'product_selling_price' => null,
            'product_cost_price' => null,
            'variant_cost_price' => null,
        ]);

        try {
            app(CheckoutQuoteService::class)->quote($cart->fresh(), ['country' => 'CI']);
            $this->fail('An unpriced cart must not produce a checkout quote.');
        } catch (CheckoutQuoteException $exception) {
            $this->assertStringContainsString('Pricing is unavailable', $exception->getMessage());
        }
    }

    public function test_mobile_fixed_promotion_uses_ci_xof_currency(): void
    {
        [$cart, $visitorId] = $this->createCartItem('CI', ['price' => 20]);
        $this->createFixedPromotion();

        $response = $this->withHeader('X-Guest-Token', $visitorId)
            ->getJson('/api/mobile/v1/cart?country=CI');

        $response->assertOk()
            ->assertJsonPath('data.applied_promotions.0.value', 3000)
            ->assertJsonPath('data.applied_promotions.0.value_currency', 'XOF');
        $this->assertSame($cart->id, Cart::query()->where('visitor_id', $visitorId)->value('id'));
    }

    public function test_mobile_fixed_promotion_uses_aed_currency_when_market_money_is_available(): void
    {
        config(['markets.uae_enabled' => true]);
        [, $visitorId] = $this->createCartItem('AE', [
            'price' => 20,
            'product_cost_price' => 10,
            'pricing_meta' => [
                'weight_kg' => 1,
                'cj_shipping' => 2,
                'margin_used' => 0.45,
                'category_multiplier' => 1.2,
            ],
        ]);
        $this->createFixedPromotion();

        $this->withHeader('X-Guest-Token', $visitorId)
            ->getJson('/api/mobile/v1/cart?country=AE')
            ->assertOk()
            ->assertJsonPath('data.applied_promotions.0.value', 18.36)
            ->assertJsonPath('data.applied_promotions.0.value_currency', 'AED');
    }

    public function test_mobile_cart_with_missing_market_fx_does_not_emit_a_fixed_promotion_value(): void
    {
        config(['markets.uae_enabled' => true, 'currency.rates.USD_AED' => null]);
        [, $visitorId] = $this->createCartItem('AE', [
            'price' => 20,
            'product_cost_price' => 10,
            'pricing_meta' => [
                'weight_kg' => 1,
                'cj_shipping' => 2,
                'margin_used' => 0.45,
                'category_multiplier' => 1.2,
            ],
        ]);
        $this->createFixedPromotion();

        $this->withHeader('X-Guest-Token', $visitorId)
            ->getJson('/api/mobile/v1/cart?country=AE')
            ->assertOk()
            ->assertJsonPath('data.price_unavailable', true)
            ->assertJsonPath('data.subtotal', null)
            ->assertJsonPath('data.total', null)
            ->assertJsonPath('data.applied_promotions', []);
    }

    private function cartPage(string $visitorId, string $country)
    {
        return $this->withSession([StorefrontMarket::SESSION_KEY => $country])
            ->withCookie(VisitTrackingService::WEBSITE_COOKIE, $visitorId)
            ->get('/cart');
    }

    private function createCartItem(string $country, array $overrides = []): array
    {
        $cart = Cart::query()->create(['visitor_id' => 'gst_cart_safety_'.Str::uuid()]);
        [, , , $item] = $this->addCartItem($cart, $overrides);

        return [$cart, $cart->visitor_id, $item];
    }

    private function addCartItem(Cart $cart, array $overrides = []): array
    {
        $product = Product::factory()->create([
            'available_uae' => true,
            'category_id' => null,
            'currency' => 'USD',
            'selling_price' => array_key_exists('product_selling_price', $overrides) ? $overrides['product_selling_price'] : 30,
            'cost_price' => array_key_exists('product_cost_price', $overrides) ? $overrides['product_cost_price'] : 10,
            'default_fulfillment_provider_id' => $overrides['provider_id'] ?? null,
            'pricing_meta' => $overrides['pricing_meta'] ?? [],
        ]);
        $variant = ! ($overrides['without_variant'] ?? false)
            ? ProductVariant::factory()->create([
                'product_id' => $product->id,
                'price' => array_key_exists('price', $overrides) ? $overrides['price'] : 20,
                'cost_price' => array_key_exists('variant_cost_price', $overrides) ? $overrides['variant_cost_price'] : 10,
                'currency' => 'USD',
                'metadata' => $overrides['metadata'] ?? [],
            ])
            : null;
        $item = CartItem::query()->create([
            'cart_id' => $cart->id,
            'product_id' => $product->id,
            'variant_id' => $variant?->id,
            'fulfillment_provider_id' => $overrides['provider_id'] ?? null,
            'quantity' => 2,
        ]);

        return [$cart, $product, $variant, $item];
    }

    private function createFixedPromotion(): Promotion
    {
        return Promotion::query()->create([
            'market' => 'all',
            'name' => 'Fixed cart offer',
            'description' => 'Cart test promotion',
            'type' => 'auto_discount',
            'value_type' => 'fixed',
            'value' => 5,
            'priority' => 1,
            'is_active' => true,
            'stacking_rule' => 'combinable',
        ]);
    }
}

<?php

declare(strict_types=1);

namespace Tests\Feature\Api\Mobile\V1;

use App\Domain\Products\Models\Product;
use App\Domain\Products\Models\ProductVariant;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Payment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CheckoutMarketGuardTest extends TestCase
{
    use RefreshDatabase;

    private function cartWithItem(Customer $customer): Cart
    {
        $product = Product::query()->create([
            'slug' => 'mobile-guard-'.Str::random(8),
            'name' => 'Mobile Guard Product',
            'status' => 'active',
            'currency' => 'USD',
            'selling_price' => 31.50,
        ]);

        $variant = ProductVariant::query()->create([
            'product_id' => $product->id,
            'title' => 'Default',
            'sku' => 'SKU-'.Str::random(8),
            'price' => 31.50,
            'currency' => 'USD',
            'weight_grams' => 1000,
        ]);

        $cart = Cart::query()->create(['user_id' => $customer->id]);

        CartItem::query()->create([
            'cart_id' => $cart->id,
            'product_id' => $product->id,
            'variant_id' => $variant->id,
            'quantity' => 1,
        ]);

        return $cart;
    }

    public function test_mobile_checkout_confirm_rejects_uae_while_checkout_is_disabled(): void
    {
        config([
            'markets.uae_enabled' => true,
            'markets.checkout_enabled.uae' => false,
        ]);
        $customer = Customer::factory()->create(['email_verified_at' => now()]);
        Sanctum::actingAs($customer);
        $this->cartWithItem($customer);

        $response = $this->postJson('/api/mobile/v1/checkout/confirm', [
            'email' => $customer->email,
            'phone' => '+971500000000',
            'first_name' => 'Test',
            'line1' => '1 Test Street',
            'city' => 'Dubai',
            'state' => 'Dubai',
            'postal_code' => '00000',
            'country' => 'AE',
            'payment_method' => 'card',
        ]);

        $response->assertStatus(422)
            ->assertJsonPath('success', false)
            ->assertJsonPath('message', 'Checkout is not available for this destination yet.');

        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('payments', 0);
    }

    public function test_uae_visibility_gate_blocks_checkout_even_if_checkout_flag_is_accidentally_enabled(): void
    {
        config([
            'markets.uae_enabled' => false,
            'markets.checkout_enabled.uae' => true,
        ]);
        $customer = Customer::factory()->create(['email_verified_at' => now()]);
        Sanctum::actingAs($customer);
        $this->cartWithItem($customer);

        $this->postJson('/api/mobile/v1/checkout/confirm', [
            'email' => $customer->email,
            'phone' => '+971500000000',
            'first_name' => 'Test',
            'line1' => '1 Test Street',
            'city' => 'Dubai',
            'country' => 'AE',
            'payment_method' => 'card',
        ])->assertStatus(422)
            ->assertJsonPath('code', 'market_disabled');

        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('payments', 0);
    }

    public function test_mobile_ci_checkout_uses_authoritative_quote_and_ignores_client_money_fields(): void
    {
        $customer = Customer::factory()->create(['email_verified_at' => now()]);
        Sanctum::actingAs($customer);
        $this->cartWithItem($customer);

        $product = Product::query()->latest('id')->firstOrFail();
        $sellingPrice = $product->selling_price;
        $pricingMeta = $product->pricing_meta;

        $response = $this->postJson('/api/mobile/v1/checkout/confirm', [
            'email' => $customer->email,
            'phone' => '+22500000000',
            'first_name' => 'Test',
            'line1' => '1 Test Street',
            'city' => 'Abidjan',
            'country' => 'CI',
            'payment_method' => 'card',
            'total' => 1,
            'grand_total' => 1,
            'currency' => 'USD',
            'fx_rate' => 1,
            'converted_prices' => [1],
        ]);

        $response->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonStructure(['data' => ['order_number', 'payment_reference']]);

        $order = Order::query()->latest('id')->firstOrFail();
        $payment = Payment::query()->latest('id')->firstOrFail();

        $this->assertSame('ci', $order->market);
        $this->assertSame('USD', $order->base_currency);
        $this->assertSame('XOF', $order->currency);
        $this->assertSame(600.0, (float) $order->fx_rate_used);
        $this->assertGreaterThan(1.0, (float) $order->grand_total);
        $this->assertSame((float) $order->grand_total, (float) $payment->amount);
        $this->assertSame($order->currency, $payment->currency);
        $this->assertSame($sellingPrice, $product->refresh()->selling_price);
        $this->assertSame($pricingMeta, $product->pricing_meta);
    }

    public function test_mobile_ci_checkout_rejects_unpriced_line_without_creating_an_order_or_deleting_it(): void
    {
        $customer = Customer::factory()->create(['email_verified_at' => now()]);
        Sanctum::actingAs($customer);

        $product = Product::query()->create([
            'slug' => 'mobile-unpriced-'.Str::random(8),
            'name' => 'Unpriced Product',
            'status' => 'active',
            'currency' => 'USD',
            'selling_price' => null,
            'cost_price' => null,
        ]);
        $variant = ProductVariant::query()->create([
            'product_id' => $product->id,
            'title' => 'Unpriced',
            'sku' => 'SKU-'.Str::random(8),
            'price' => 0,
            'cost_price' => null,
            'currency' => 'USD',
        ]);
        $cart = Cart::query()->create(['user_id' => $customer->id]);
        $line = CartItem::query()->create([
            'cart_id' => $cart->id,
            'product_id' => $product->id,
            'variant_id' => $variant->id,
            'quantity' => 2,
        ]);

        $response = $this->postJson('/api/mobile/v1/checkout/confirm', [
            'email' => $customer->email,
            'phone' => '+22500000000',
            'first_name' => 'Test',
            'line1' => '1 Test Street',
            'city' => 'Abidjan',
            'country' => 'CI',
            'payment_method' => 'card',
        ]);

        $response->assertStatus(422)
            ->assertJsonPath('success', false);
        $this->assertStringContainsString('Pricing is unavailable', (string) $response->json('message'));

        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('payments', 0);
        $this->assertDatabaseHas('cart_items', [
            'id' => $line->id,
            'product_id' => $product->id,
            'variant_id' => $variant->id,
            'quantity' => 2,
        ]);
    }

    public function test_mobile_payment_initialize_rejects_aed_order_before_creating_payment(): void
    {
        $customer = Customer::factory()->create(['email_verified_at' => now()]);
        Sanctum::actingAs($customer);

        $order = Order::query()->create([
            'number' => 'DS-'.Str::upper(Str::random(10)),
            'customer_id' => $customer->id,
            'email' => $customer->email,
            'status' => 'pending',
            'payment_status' => 'unpaid',
            'currency' => 'AED',
            'subtotal' => 100,
            'shipping_total' => 0,
            'tax_total' => 0,
            'discount_total' => 0,
            'grand_total' => 100,
            'placed_at' => now(),
        ]);

        $response = $this->postJson('/api/mobile/v1/payments/initialize', [
            'order_number' => $order->number,
            'method' => 'card',
        ]);

        $response->assertStatus(422)
            ->assertJsonPath('success', false)
            ->assertJsonPath('message', 'Paystack checkout is not available for this currency.');

        $this->assertDatabaseCount('payments', 0);
    }
}

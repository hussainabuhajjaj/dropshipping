<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use App\Models\WhatsAppOrderIntent;
use App\Support\StorefrontMarket;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class WhatsAppOrderIntentTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_can_create_product_whatsapp_intent(): void
    {
        $category = Category::factory()->create();
        $product = Product::factory()->create([
            'category_id' => $category->id,
            'is_active' => true,
            'selling_price' => 25,
        ]);

        $variant = ProductVariant::factory()->create([
            'product_id' => $product->id,
            'price' => 25,
            'stock_on_hand' => 10,
            'currency' => 'USD',
        ]);

        $response = $this->withSession([StorefrontMarket::SESSION_KEY => 'CI'])
            ->postJson('/api/whatsapp-intents', [
            'mode' => 'product',
            'product_id' => $product->id,
            'variant_id' => $variant->id,
            'quantity' => 2,
            'channel' => 'web',
        ]);

        $response->assertCreated()
            ->assertJsonPath('status', 'pending')
            ->assertJsonPath('totals.items_count', 2);

        $intent = WhatsAppOrderIntent::query()->firstOrFail();
        $this->assertTrue($intent->snapshot['shipping_quote']['destination_pending']);

        $this->assertDatabaseCount('whatsapp_order_intents', 1);
        $this->assertDatabaseHas('whatsapp_order_intents', [
            'intent_type' => 'product',
            'status' => 'pending',
            'items_count' => 2,
        ]);
    }

    public function test_create_accepts_an_explicit_shipping_country_for_intent_quote(): void
    {
        $category = Category::factory()->create();
        $product = Product::factory()->create([
            'category_id' => $category->id,
            'is_active' => true,
            'selling_price' => 25,
        ]);
        $variant = ProductVariant::factory()->create([
            'product_id' => $product->id,
            'price' => 25,
            'stock_on_hand' => 10,
            'currency' => 'USD',
        ]);

        $response = $this->withSession([StorefrontMarket::SESSION_KEY => 'CI'])
            ->postJson('/api/whatsapp-intents', [
            'mode' => 'product',
            'product_id' => $product->id,
            'variant_id' => $variant->id,
            'country' => 'CI',
        ]);
        $response->assertCreated();
    }

    public function test_uae_customers_cannot_order_through_whatsapp(): void
    {
        config(['markets.uae_enabled' => true]);

        foreach ([['AE', []], ['CI', ['country' => 'AE']]] as [$session, $extra]) {
            $this->withSession([StorefrontMarket::SESSION_KEY => $session])
                ->postJson('/api/whatsapp-intents', ['mode' => 'product', 'product_id' => 1] + $extra)
                ->assertStatus(422)
                ->assertJsonPath('message', 'Please place your order on the website. WhatsApp is for support only.');
        }

        $this->assertDatabaseCount('whatsapp_order_intents', 0);
    }

    public function test_admin_can_convert_whatsapp_intent_into_order(): void
    {
        $category = Category::factory()->create();
        $product = Product::factory()->create([
            'category_id' => $category->id,
            'is_active' => true,
            'selling_price' => 40,
        ]);

        $variant = ProductVariant::factory()->create([
            'product_id' => $product->id,
            'price' => 40,
            'stock_on_hand' => 5,
            'currency' => 'USD',
        ]);

        $reference = $this->withSession([StorefrontMarket::SESSION_KEY => 'CI'])
            ->postJson('/api/whatsapp-intents', [
            'mode' => 'product',
            'product_id' => $product->id,
            'variant_id' => $variant->id,
            'quantity' => 1,
            'channel' => 'web',
        ])->json('reference');

        $admin = User::factory()->create(['role' => 'admin']);

        $response = $this->actingAs($admin, 'admin')->postJson("/api/whatsapp-intents/{$reference}/convert", [
            'name' => 'WhatsApp Buyer',
            'email' => 'buyer@example.com',
            'phone' => '+22501020304',
            'line1' => 'Abidjan Street',
            'city' => 'Abidjan',
            'country' => 'CI',
        ]);

        $response->assertOk()
            ->assertJsonPath('status', 'converted');

        $intent = WhatsAppOrderIntent::query()->where('reference', $reference)->firstOrFail();

        $this->assertSame('converted', $intent->status);
        $this->assertNotNull($intent->converted_order_id);
        $this->assertDatabaseHas('payments', [
            'provider' => 'whatsapp',
            'provider_reference' => $reference,
        ]);
    }
}

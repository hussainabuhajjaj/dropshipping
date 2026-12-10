<?php

declare(strict_types=1);

namespace Tests\Feature\Api\Mobile\V1;

use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Category;
use App\Models\StorefrontCollection;
use App\Services\Checkout\CheckoutQuoteException;
use App\Services\Checkout\CheckoutQuoteService;
use App\Services\Pricing\MarketPriceContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class MarketApiParityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['markets.uae_enabled' => true]);
    }

    public function test_api_rejects_uae_market_activation_when_visibility_is_disabled(): void
    {
        config(['markets.uae_enabled' => false]);

        $this->getJson('/api/mobile/v1/products?country=AE')
            ->assertStatus(422)
            ->assertJsonPath('code', 'market_disabled');

        $this->getJson('/api/mobile/v1/products?market=uae')
            ->assertStatus(422)
            ->assertJsonPath('code', 'market_disabled');

        $this->withHeaders(['X-Market' => 'uae'])
            ->getJson('/api/mobile/v1/products')
            ->assertStatus(422)
            ->assertJsonPath('code', 'market_disabled');

        $this->postJson('/api/mobile/v1/translations/register', [
            'country' => 'CI',
            'market' => 'uae',
        ])->assertStatus(422)
            ->assertJsonPath('code', 'market_disabled');
    }

    public function test_ci_product_api_remains_available_when_uae_market_is_hidden(): void
    {
        config(['markets.uae_enabled' => false, 'currency.rates.USD_XOF' => 600]);
        Product::factory()->create([
            'available_uae' => true,
            'category_id' => null,
            'selling_price' => 80,
            'currency' => 'USD',
        ]);

        $this->getJson('/api/mobile/v1/products?per_page=1&country=CI')
            ->assertOk()
            ->assertJsonPath('meta.market.id', 'ci')
            ->assertJsonPath('meta.market.currency', 'XOF')
            ->assertJsonPath('data.0.price', 48000);
    }

    public function test_mobile_product_api_serializes_ci_uae_and_unknown_markets_without_cross_market_fallback(): void
    {
        config(['currency.rates.USD_XOF' => 600, 'currency.rates.USD_AED' => 4]);
        $product = Product::factory()->create([
            'available_uae' => true,
            'category_id' => null,
            'selling_price' => 80,
            'currency' => 'USD',
            'cost_price' => 10,
            'pricing_meta' => [
                'weight_kg' => 1,
                'cj_shipping' => 2,
                'margin_used' => 0.45,
            ],
        ]);
        ProductVariant::factory()->create([
            'product_id' => $product->id,
            'price' => 80,
            'cost_price' => 10,
            'currency' => 'USD',
            'weight_grams' => 1000,
        ]);
        $storedPrice = (float) $product->selling_price;

        $ci = $this->getJson('/api/mobile/v1/products?per_page=1&country=CI');
        $ci->assertOk()
            ->assertJsonPath('meta.market.id', 'ci')
            ->assertJsonPath('meta.market.currency', 'XOF')
            ->assertJsonPath('data.0.market', 'ci')
            ->assertJsonPath('data.0.currency', 'XOF')
            ->assertJsonPath('data.0.price', 48000);

        $uae = $this->getJson('/api/mobile/v1/products?per_page=1&country=AE');
        $uae->assertOk()
            ->assertJsonPath('meta.market.id', 'uae')
            ->assertJsonPath('meta.market.currency', 'AED')
            ->assertJsonPath('data.0.market', 'uae')
            ->assertJsonPath('data.0.currency', 'AED')
            ->assertJsonPath('data.0.price', 69.6);

        $unknown = $this->getJson('/api/mobile/v1/products?per_page=1&country=FR');
        $unknown->assertOk()
            ->assertJsonPath('meta.market.id', null)
            ->assertJsonPath('meta.market.selection_required', true)
            ->assertJsonPath('data.0.price', null)
            ->assertJsonPath('data.0.currency', null)
            ->assertJsonPath('data.0.price_unavailable', true)
            ->assertJsonPath('data.0.price_unavailable_reason', 'market_required');

        $this->assertSame($storedPrice, (float) $product->refresh()->selling_price);
    }

    public function test_missing_uae_fx_returns_unavailable_prices_instead_of_usd_or_server_error(): void
    {
        config(['currency.rates.USD_AED' => null]);
        Product::factory()->create([
            'available_uae' => true,
            'category_id' => null,
            'selling_price' => 80,
            'currency' => 'USD',
            'cost_price' => 10,
            'pricing_meta' => ['weight_kg' => 1, 'margin_used' => 0.45],
        ]);

        $response = $this->getJson('/api/mobile/v1/products?per_page=1&country=AE');

        $response->assertOk()
            ->assertJsonPath('meta.market.pricing_available', false)
            ->assertJsonPath('data.0.price', null)
            ->assertJsonPath('data.0.currency', 'AED')
            ->assertJsonPath('data.0.price_unavailable', true)
            ->assertJsonPath('data.0.price_unavailable_reason', 'market_fx_unconfigured');
    }

    public function test_mobile_cart_explicitly_marks_an_unavailable_uae_price_and_withholds_totals(): void
    {
        config(['currency.rates.USD_AED' => 4]);
        $product = Product::factory()->create([
            'available_uae' => true,
            'category_id' => null,
            'selling_price' => 25,
            'currency' => 'USD',
            'cost_price' => null,
            'pricing_meta' => [],
            'default_fulfillment_provider_id' => null,
        ]);
        $variant = ProductVariant::factory()->create([
            'product_id' => $product->id,
            'price' => 25,
            'cost_price' => null,
            'currency' => 'USD',
            'weight_grams' => null,
            'compare_at_price' => 50,
        ]);
        $guestToken = 'gst_'.Str::lower(Str::random(24));
        $cart = Cart::query()->create(['visitor_id' => $guestToken]);
        CartItem::query()->create([
            'cart_id' => $cart->id,
            'product_id' => $product->id,
            'variant_id' => $variant->id,
            'quantity' => 1,
        ]);

        $response = $this->withHeader('X-Guest-Token', $guestToken)
            ->getJson('/api/mobile/v1/cart?country=AE');

        $response->assertOk()
            ->assertJsonPath('meta.market.id', 'uae')
            ->assertJsonPath('data.market', 'uae')
            ->assertJsonPath('data.currency', 'AED')
            ->assertJsonPath('data.price_unavailable', true)
            ->assertJsonPath('data.price_unavailable_reason', 'market_price_unavailable')
            ->assertJsonPath('data.lines.0.price', null)
            ->assertJsonPath('data.lines.0.price_unavailable', true)
            ->assertJsonPath('data.lines.0.price_unavailable_reason', 'market_price_unavailable')
            ->assertJsonPath('data.subtotal', null)
            ->assertJsonPath('data.total', null);

        config(['currency.rates.USD_AED' => null]);
        $product->update([
            'cost_price' => 10,
            'pricing_meta' => ['weight_kg' => 1, 'margin_used' => 0.45],
        ]);
        $variant->update(['cost_price' => 10, 'weight_grams' => 1000]);

        $fxResponse = $this->withHeader('X-Guest-Token', $guestToken)
            ->getJson('/api/mobile/v1/cart?country=AE');

        $fxResponse->assertOk()
            ->assertJsonPath('data.price_unavailable_reason', 'market_fx_unconfigured')
            ->assertJsonPath('data.lines.0.price', null)
            ->assertJsonPath('data.lines.0.compare_at_price', null)
            ->assertJsonPath('data.subtotal', null)
            ->assertJsonPath('data.total', null);
    }

    public function test_ci_cart_uses_stored_price_and_marks_an_unpriced_line_without_fabricating_a_total(): void
    {
        config(['currency.rates.USD_XOF' => 600]);
        $guestToken = 'gst_'.Str::lower(Str::random(24));
        $cart = Cart::query()->create(['visitor_id' => $guestToken]);
        $validProduct = Product::factory()->create([
            'available_uae' => true,
            'category_id' => null,
            'selling_price' => 40,
            'cost_price' => null,
            'default_fulfillment_provider_id' => null,
        ]);
        $validVariant = ProductVariant::factory()->create([
            'product_id' => $validProduct->id,
            'price' => 31.5,
            'cost_price' => null,
        ]);
        $unpricedProduct = Product::factory()->create([
            'available_uae' => true,
            'category_id' => null,
            'selling_price' => null,
            'cost_price' => null,
            'default_fulfillment_provider_id' => null,
        ]);
        $unpricedVariant = ProductVariant::factory()->create([
            'product_id' => $unpricedProduct->id,
            'price' => 0,
            'cost_price' => null,
        ]);
        $validLine = CartItem::query()->create([
            'cart_id' => $cart->id,
            'product_id' => $validProduct->id,
            'variant_id' => $validVariant->id,
            'quantity' => 2,
        ]);
        $unpricedLine = CartItem::query()->create([
            'cart_id' => $cart->id,
            'product_id' => $unpricedProduct->id,
            'variant_id' => $unpricedVariant->id,
            'quantity' => 3,
        ]);

        $response = $this->withHeader('X-Guest-Token', $guestToken)
            ->getJson('/api/mobile/v1/cart?country=CI');

        $response->assertOk()
            ->assertJsonPath('data.price_unavailable', true)
            ->assertJsonPath('data.price_unavailable_reason', 'market_price_unavailable')
            ->assertJsonPath('data.subtotal', null)
            ->assertJsonPath('data.total', null)
            ->assertJsonCount(2, 'data.lines')
            ->assertJsonPath('data.lines.0.price', 18900)
            ->assertJsonPath('data.lines.0.quantity', 2)
            ->assertJsonPath('data.lines.0.variant_id', $validVariant->id)
            ->assertJsonPath('data.lines.1.price', null)
            ->assertJsonPath('data.lines.1.price_unavailable', true)
            ->assertJsonPath('data.lines.1.quantity', 3)
            ->assertJsonPath('data.lines.1.variant_id', $unpricedVariant->id);

        $this->assertDatabaseHas('cart_items', ['id' => $validLine->id, 'quantity' => 2]);
        $this->assertDatabaseHas('cart_items', ['id' => $unpricedLine->id, 'quantity' => 3]);
    }

    public function test_multiple_unavailable_uae_lines_remain_visible_and_withhold_all_totals(): void
    {
        config(['currency.rates.USD_AED' => 4]);
        $guestToken = 'gst_'.Str::lower(Str::random(24));
        $cart = Cart::query()->create(['visitor_id' => $guestToken]);
        $lines = [];

        foreach ([2, 4] as $quantity) {
            $product = Product::factory()->create([
                'available_uae' => true,
                'category_id' => null,
                'selling_price' => 25,
                'cost_price' => null,
                'pricing_meta' => [],
                'default_fulfillment_provider_id' => null,
            ]);
            $variant = ProductVariant::factory()->create([
                'product_id' => $product->id,
                'price' => 25,
                'cost_price' => null,
                'weight_grams' => null,
            ]);
            $lines[] = CartItem::query()->create([
                'cart_id' => $cart->id,
                'product_id' => $product->id,
                'variant_id' => $variant->id,
                'quantity' => $quantity,
            ]);
        }

        $response = $this->withHeader('X-Guest-Token', $guestToken)
            ->getJson('/api/mobile/v1/cart?country=AE');

        $response->assertOk()
            ->assertJsonPath('data.price_unavailable', true)
            ->assertJsonPath('data.subtotal', null)
            ->assertJsonPath('data.total', null)
            ->assertJsonCount(2, 'data.lines')
            ->assertJsonPath('data.lines.0.price', null)
            ->assertJsonPath('data.lines.0.price_unavailable', true)
            ->assertJsonPath('data.lines.0.quantity', 2)
            ->assertJsonPath('data.lines.1.price', null)
            ->assertJsonPath('data.lines.1.price_unavailable', true)
            ->assertJsonPath('data.lines.1.quantity', 4);

        foreach ($lines as $line) {
            $this->assertDatabaseHas('cart_items', ['id' => $line->id, 'quantity' => $line->quantity]);
        }
    }

    public function test_mobile_cart_reprices_existing_rows_after_fx_recovery_and_market_switch(): void
    {
        config(['currency.rates.USD_AED' => null, 'currency.rates.USD_XOF' => 600]);
        $guestToken = 'gst_'.Str::lower(Str::random(24));
        $cart = Cart::query()->create(['visitor_id' => $guestToken]);
        $product = Product::factory()->create([
            'available_uae' => true,
            'category_id' => null,
            'selling_price' => 80,
            'currency' => 'USD',
            'cost_price' => 10,
            'pricing_meta' => ['weight_kg' => 1, 'cj_shipping' => 2, 'margin_used' => 0.45],
            'default_fulfillment_provider_id' => null,
        ]);
        $variant = ProductVariant::factory()->create([
            'product_id' => $product->id,
            'price' => 25,
            'cost_price' => 10,
            'currency' => 'USD',
            'weight_grams' => 1000,
        ]);
        $line = CartItem::query()->create([
            'cart_id' => $cart->id,
            'product_id' => $product->id,
            'variant_id' => $variant->id,
            'quantity' => 3,
        ]);

        $withoutFx = $this->withHeader('X-Guest-Token', $guestToken)
            ->getJson('/api/mobile/v1/cart?country=AE');
        $withoutFx->assertOk()
            ->assertJsonPath('data.lines.0.price', null)
            ->assertJsonPath('data.price_unavailable', true)
            ->assertJsonPath('data.total', null);

        try {
            app(CheckoutQuoteService::class)->quote($cart->fresh(), ['country' => 'AE']);
            $this->fail('Expected checkout quote to reject the missing UAE FX rate.');
        } catch (CheckoutQuoteException $exception) {
            $this->assertStringContainsString('Pricing is unavailable', $exception->getMessage());
        }
        $this->assertDatabaseHas('cart_items', ['id' => $line->id, 'quantity' => 3]);

        config(['currency.rates.USD_AED' => 4]);
        $withFx = $this->withHeader('X-Guest-Token', $guestToken)
            ->getJson('/api/mobile/v1/cart?country=AE');
        $withFx->assertOk()
            ->assertJsonPath('data.lines.0.price', 69.6)
            ->assertJsonPath('data.lines.0.quantity', 3)
            ->assertJsonPath('data.price_unavailable', false)
            ->assertJsonPath('data.subtotal', 208.8);
        $this->assertIsNumeric($withFx->json('data.total'));

        $ci = $this->withHeader('X-Guest-Token', $guestToken)
            ->getJson('/api/mobile/v1/cart?country=CI');
        $ci->assertOk()
            ->assertJsonPath('data.lines.0.price', 15000)
            ->assertJsonPath('data.lines.0.quantity', 3)
            ->assertJsonPath('data.lines.0.variant_id', $variant->id);

        $this->assertDatabaseHas('cart_items', [
            'id' => $line->id,
            'product_id' => $product->id,
            'variant_id' => $variant->id,
            'quantity' => 3,
        ]);
    }

    public function test_cart_summary_preserves_invalid_cj_line_and_withholds_totals(): void
    {
        $this->ensureCjProvider();
        $product = Product::factory()->create([
            'available_uae' => true,
            'category_id' => null,
            'default_fulfillment_provider_id' => 1,
            'selling_price' => 25,
        ]);
        $variant = ProductVariant::factory()->create([
            'product_id' => $product->id,
            'price' => 25,
            'metadata' => [],
        ]);
        $cart = Cart::query()->create(['session_id' => 'cart-preserve-'.Str::random(8)]);
        $line = CartItem::query()->create([
            'cart_id' => $cart->id,
            'product_id' => $product->id,
            'variant_id' => $variant->id,
            'fulfillment_provider_id' => 1,
            'quantity' => 2,
        ]);
        app(MarketPriceContext::class)->setCountry('CI');

        $summary = $cart->load('items.product', 'items.variant')->getSummery();

        $this->assertTrue($summary['shipping_unavailable']);
        $this->assertNull($summary['subtotal']);
        $this->assertNull($summary['total']);
        $this->assertDatabaseHas('cart_items', [
            'id' => $line->id,
            'product_id' => $product->id,
            'variant_id' => $variant->id,
            'quantity' => 2,
        ]);
    }

    public function test_checkout_quote_rejects_unpriced_ci_line_without_removing_it(): void
    {
        $product = Product::factory()->create([
            'available_uae' => true,
            'category_id' => null,
            'selling_price' => null,
            'cost_price' => null,
            'default_fulfillment_provider_id' => null,
        ]);
        $variant = ProductVariant::factory()->create([
            'product_id' => $product->id,
            'price' => 0,
            'cost_price' => null,
        ]);
        $cart = Cart::query()->create(['session_id' => 'quote-preserve-'.Str::random(8)]);
        $line = CartItem::query()->create([
            'cart_id' => $cart->id,
            'product_id' => $product->id,
            'variant_id' => $variant->id,
            'quantity' => 5,
        ]);

        try {
            app(CheckoutQuoteService::class)->quote($cart, ['country' => 'CI']);
            $this->fail('Expected quote generation to reject the unpriced line.');
        } catch (CheckoutQuoteException $exception) {
            $this->assertStringContainsString('Pricing is unavailable', $exception->getMessage());
        }

        $this->assertDatabaseHas('cart_items', [
            'id' => $line->id,
            'product_id' => $product->id,
            'variant_id' => $variant->id,
            'quantity' => 5,
        ]);
    }

    public function test_checkout_quote_rejects_invalid_ci_shipping_without_removing_cj_line(): void
    {
        $this->ensureCjProvider();
        $product = Product::factory()->create([
            'available_uae' => true,
            'category_id' => null,
            'default_fulfillment_provider_id' => 1,
            'selling_price' => 25,
        ]);
        $variant = ProductVariant::factory()->create([
            'product_id' => $product->id,
            'price' => 25,
            'metadata' => [],
        ]);
        $cart = Cart::query()->create(['session_id' => 'cj-quote-preserve-'.Str::random(8)]);
        $line = CartItem::query()->create([
            'cart_id' => $cart->id,
            'product_id' => $product->id,
            'variant_id' => $variant->id,
            'fulfillment_provider_id' => 1,
            'quantity' => 2,
        ]);

        try {
            app(CheckoutQuoteService::class)->quote($cart, ['country' => 'CI']);
            $this->fail('Expected quote generation to reject unavailable shipping.');
        } catch (CheckoutQuoteException $exception) {
            $this->assertStringContainsString('No valid CJ variants', $exception->getMessage());
        }

        $this->assertDatabaseHas('cart_items', [
            'id' => $line->id,
            'product_id' => $product->id,
            'variant_id' => $variant->id,
            'quantity' => 2,
        ]);
    }

    private function ensureCjProvider(): void
    {
        DB::table('fulfillment_providers')->insertOrIgnore([
            'id' => 1,
            'name' => 'CJ Dropshipping',
            'code' => 'cj',
            'type' => 'dropshipping',
            'driver_class' => 'App\\Infrastructure\\Fulfillment\\Clients\\CJDropshippingClient',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_mobile_collection_price_sort_uses_runtime_uae_prices_not_stored_ci_prices(): void
    {
        config(['currency.rates.USD_AED' => 4]);
        $category = Category::factory()->create(['is_active' => true]);
        $lowerRuntimePrice = Product::factory()->create([
            'available_uae' => true,
            'category_id' => $category->id,
            'is_active' => true,
            'selling_price' => 100,
            'cost_price' => 10,
            'pricing_meta' => ['weight_kg' => 1, 'margin_used' => 0.45],
        ]);
        $higherRuntimePrice = Product::factory()->create([
            'available_uae' => true,
            'category_id' => $category->id,
            'is_active' => true,
            'selling_price' => 1,
            'cost_price' => 50,
            'pricing_meta' => ['weight_kg' => 1, 'margin_used' => 0.45],
        ]);
        StorefrontCollection::query()->create([
            'market' => 'all',
            'title' => 'Market sort',
            'slug' => 'market-sort',
            'is_active' => true,
            'selection_mode' => 'rules',
            'rules' => ['category_ids' => [$category->id]],
        ]);

        $response = $this->getJson('/api/mobile/v1/collections/market-sort?country=AE&sort=price_asc');

        $response->assertOk()
            ->assertJsonPath('meta.market.id', 'uae')
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('data.products.0.id', $lowerRuntimePrice->id)
            ->assertJsonPath('data.products.0.currency', 'AED')
            ->assertJsonPath('data.products.1.id', $higherRuntimePrice->id)
            ->assertJsonPath('data.products.1.currency', 'AED');
    }
}

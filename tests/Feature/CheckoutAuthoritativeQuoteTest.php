<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Common\Models\Address;
use App\Domain\Fulfillment\Services\CJFreightService;
use App\Domain\Products\Models\Product;
use App\Domain\Products\Models\ProductVariant;
use App\Infrastructure\Payments\Paystack\PaystackService;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Customer;
use App\Models\GiftCard;
use App\Models\MarketSetting;
use App\Models\Order;
use App\Models\Payment;
use App\Services\Checkout\CheckoutQuoteException;
use App\Services\Checkout\CheckoutQuoteService;
use App\Services\Checkout\OrderMoneySnapshot;
use App\Support\StorefrontMarket;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Mockery;
use Tests\TestCase;

class CheckoutAuthoritativeQuoteTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['markets.uae_enabled' => true]);
    }

    private function returningCustomer(): array
    {
        $customer = Customer::factory()->create();

        $address = Address::factory()->create([
            'customer_id' => $customer->id,
            'country' => 'CI',
            'state' => 'Abidjan',
            'city' => 'Abidjan',
            'postal_code' => '00225',
            'type' => 'shipping',
        ]);

        Order::factory()->create([
            'customer_id' => $customer->id,
            'email' => $customer->email,
            'payment_status' => 'paid',
            'shipping_address_id' => $address->id,
            'billing_address_id' => $address->id,
        ]);

        return [$customer, $address];
    }

    private function productWithVariant(?int $providerId = null): array
    {
        if ($providerId === 1) {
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

        $product = Product::query()->create([
            'available_uae' => true,
            'slug' => 'quote-test-'.Str::random(8),
            'name' => 'Quote Test Product',
            'status' => 'active',
            'currency' => 'USD',
            'cost_price' => 10.0,
            'selling_price' => 26.10,
            'default_fulfillment_provider_id' => $providerId,
            'pricing_meta' => [
                'weight_kg' => 1.0,
                'cj_shipping' => 2.0,
                'external_shipping' => 3.0,
                'margin_used' => 0.45,
                'category_multiplier' => 1.2,
            ],
        ]);

        $variant = ProductVariant::query()->create([
            'product_id' => $product->id,
            'title' => 'Default',
            'sku' => 'SKU-'.Str::random(8),
            'price' => 31.50,
            'currency' => 'USD',
            'weight_grams' => 1000,
            'metadata' => $providerId === 1 ? ['cj_vid' => 'VID-TEST-1'] : [],
        ]);

        return [$product, $variant];
    }

    private function cartFor(Customer $customer, Product $product, ProductVariant $variant, int $quantity = 1, ?int $providerId = null): Cart
    {
        $cart = Cart::query()->create(['user_id' => $customer->id]);

        CartItem::query()->create([
            'cart_id' => $cart->id,
            'product_id' => $product->id,
            'variant_id' => $variant->id,
            'fulfillment_provider_id' => $providerId,
            'quantity' => $quantity,
        ]);

        return $cart->load('items');
    }

    private function fakeCjFreight(array $options, int $times = 1): void
    {
        $freight = Mockery::mock(CJFreightService::class);
        $expectation = $freight->shouldReceive('quote');
        if ($times === 0) {
            $expectation->never();
        } else {
            $expectation->times($times);
        }
        $expectation->andReturn($options);

        $this->app->instance(CJFreightService::class, $freight);
    }

    private function fakePaystack(int $times = 1): void
    {
        $paystack = Mockery::mock(PaystackService::class);
        $expectation = $paystack->shouldReceive('initializeTransaction');

        if ($times === 0) {
            $expectation->never();
        } else {
            $expectation->times($times);
        }

        $expectation->andReturnUsing(function ($order, $payment) {
            return [
                'authorization_url' => 'https://pay.test/'.$payment->provider_reference,
                'reference' => $payment->provider_reference,
            ];
        });

        $this->app->instance(PaystackService::class, $paystack);
    }

    public function test_ci_quote_uses_stored_prices_and_converts_once_to_xof(): void
    {
        [$customer] = $this->returningCustomer();
        [$product, $variant] = $this->productWithVariant();
        $cart = $this->cartFor($customer, $product, $variant);

        $quote = app(CheckoutQuoteService::class)->quote($cart, [
            'country' => 'CI',
            'city' => 'Abidjan',
        ]);

        $this->assertSame('ci', $quote->market);
        $this->assertSame('XOF', $quote->currency);
        $this->assertSame(18900.0, $quote->subtotal);
        $this->assertSame(0.0, $quote->shippingTotal);
        $this->assertSame(0.0, $quote->discountTotal);
        $this->assertSame(18900.0, $quote->grandTotal);
        $this->assertSame(600.0, $quote->fxSnapshot->rate);
        $this->assertCount(1, $quote->lines);
        $this->assertSame(31.50, $quote->lines[0]->unitPriceBase);
        $this->assertSame(18900.0, $quote->lines[0]->unitPrice);
    }

    public function test_unsupported_country_fails_instead_of_defaulting_to_ci(): void
    {
        [$customer] = $this->returningCustomer();
        [$product, $variant] = $this->productWithVariant();
        $cart = $this->cartFor($customer, $product, $variant);

        $this->expectException(CheckoutQuoteException::class);
        $this->expectExceptionMessage('Unsupported shipping country: FR.');

        app(CheckoutQuoteService::class)->quote($cart, ['country' => 'FR', 'city' => 'Paris']);
    }

    public function test_uae_quote_uses_cn_to_ae_freight_and_aed_fx_snapshot(): void
    {
        config(['currency.rates.USD_AED' => 3.6725]);

        [$customer] = $this->returningCustomer();
        [$product, $variant] = $this->productWithVariant(1);
        $cart = $this->cartFor($customer, $product, $variant, 1, 1);

        $this->fakeCjFreight([[
            'logisticName' => 'CJE',
            'price' => 12.34,
            'estimatedDays' => ['min' => 7, 'max' => 12],
        ]]);

        $quote = app(CheckoutQuoteService::class)->quote($cart, [
            'country' => 'AE',
            'province' => 'Dubai',
            'city' => 'Dubai',
            'zip' => '00000',
        ]);

        $this->assertSame('uae', $quote->market);
        $this->assertSame('AED', $quote->currency);
        $this->assertSame(63.90, $quote->subtotal);
        $this->assertSame(45.32, $quote->shippingTotal);
        $this->assertSame(109.22, $quote->grandTotal);
        $this->assertSame(3.6725, $quote->fxSnapshot->rate);
        $this->assertSame('USD', $quote->fxSnapshot->baseCurrency);
        $this->assertSame('AED', $quote->fxSnapshot->quoteCurrency);
    }

    public function test_uae_quote_takes_the_cheapest_service_within_the_promised_window(): void
    {
        [$customer] = $this->returningCustomer();
        [$product, $variant] = $this->productWithVariant(1);
        $cart = $this->cartFor($customer, $product, $variant, 1, 1);
        $this->fakeCjFreight([
            ['logisticName' => 'Slow', 'price' => 12.28, 'estimatedDays' => ['label' => '12-50']],
            ['logisticName' => 'Fast', 'price' => 16.19, 'estimatedDays' => ['min' => 7, 'max' => 11]],
            ['logisticName' => 'In window', 'price' => 12.56, 'estimatedDays' => ['label' => '8-15']],
        ], 2);
        $service = fn (): string => app(CheckoutQuoteService::class)
            ->quote($cart->fresh(), ['country' => 'AE', 'city' => 'Dubai'])->shippingLines[0]['name'];

        config(['markets.markets.uae.delivery.delivery_window' => '8 to 15 days']);
        $this->assertSame('In window', $service());

        config(['markets.markets.uae.delivery.delivery_window' => '1 to 2 days']);
        $this->assertSame('Slow', $service());
    }

    public function test_uae_shipping_failure_never_falls_back_to_zero(): void
    {
        config(['currency.rates.USD_AED' => 3.6725]);

        [$customer] = $this->returningCustomer();
        [$product, $variant] = $this->productWithVariant(1);
        $cart = $this->cartFor($customer, $product, $variant, 1, 1);

        $this->fakeCjFreight([]);

        $this->expectException(CheckoutQuoteException::class);
        $this->expectExceptionMessage('CJ returned no shipping options');

        app(CheckoutQuoteService::class)->quote($cart, [
            'country' => 'AE',
            'province' => 'Dubai',
            'city' => 'Dubai',
            'zip' => '00000',
        ]);
    }

    public function test_uae_quote_fails_when_aed_rate_is_not_configured(): void
    {
        config(['currency.rates.USD_AED' => null]);

        [$customer] = $this->returningCustomer();
        [$product, $variant] = $this->productWithVariant(1);
        $cart = $this->cartFor($customer, $product, $variant, 1, 1);

        $this->fakeCjFreight([['logisticName' => 'CJE', 'price' => 12.34]], 0);

        $this->expectException(CheckoutQuoteException::class);
        $this->expectExceptionMessage('Pricing is unavailable for one or more cart items (market_fx_unconfigured).');

        app(CheckoutQuoteService::class)->quote($cart, [
            'country' => 'AE',
            'province' => 'Dubai',
            'city' => 'Dubai',
        ]);
    }

    public function test_paystack_initialization_ignores_tampered_client_total_and_currency(): void
    {
        [$customer, $address] = $this->returningCustomer();
        [$product, $variant] = $this->productWithVariant();
        $this->cartFor($customer, $product, $variant);
        $originalSellingPrice = $product->selling_price;
        $originalPricingMeta = $product->pricing_meta;

        $this->fakePaystack();
        $this->actingAs($customer, 'customer');

        $response = $this->postJson('/paystack/initialize', [
            'payment_method' => 'card',
            'email' => $customer->email,
            'phone' => '+22500000000',
            'address_id' => $address->id,
            'grand_total' => 1,
            'currency' => 'USD',
            'market' => 'uae',
            'base_total' => 0.01,
            'fx_rate' => 1,
        ]);

        $response->assertOk()->assertJsonPath('status', true);

        $order = Order::query()->latest('id')->firstOrFail();
        $payment = Payment::query()->latest('id')->firstOrFail();

        $this->assertSame('XOF', $order->currency);
        $this->assertSame('ci', $order->market);
        $this->assertSame('USD', $order->base_currency);
        $this->assertSame(31.50, (float) $order->base_total);
        $this->assertSame(600.0, (float) $order->fx_rate_used);
        $this->assertSame('config', $order->fx_rate_source);
        $this->assertNotNull($order->fx_captured_at);
        $this->assertSame(18900.0, (float) $order->subtotal);
        $this->assertSame(18900.0, (float) $order->grand_total);
        $this->assertSame(18900.0, (float) $payment->amount);
        $this->assertSame('XOF', $payment->currency);
        $this->assertSame('paystack', $payment->provider);
        $this->assertSame($order->id, $payment->order_id);
        $this->assertSame(18900.0, (float) $payment->meta['quote']['grand_total']);
        $this->assertSame(600.0, (float) $payment->meta['quote']['fx_snapshot']['rate']);
        $this->assertSame($originalSellingPrice, $product->refresh()->selling_price);
        $this->assertSame($originalPricingMeta, $product->pricing_meta);
        $this->assertDatabaseHas('order_items', [
            'order_id' => $order->id,
            'product_variant_id' => $variant->id,
            'quantity' => 1,
            'unit_price' => 18900,
            'total' => 18900,
        ]);
    }

    public function test_ci_bank_transfer_uses_authoritative_quote_and_order_snapshot(): void
    {
        [$customer, $address] = $this->returningCustomer();
        [$product, $variant] = $this->productWithVariant();
        $this->cartFor($customer, $product, $variant);
        $this->fakePaystack(0);
        $this->actingAs($customer, 'customer');

        $response = $this->postJson('/paystack/initialize', [
            'payment_method' => 'bank_transfer',
            'email' => $customer->email,
            'phone' => '+22500000000',
            'address_id' => $address->id,
            'accept_terms' => true,
            'grand_total' => 1,
            'currency' => 'USD',
        ]);

        $response->assertOk()->assertJsonPath('status', true);
        $order = Order::query()->latest('id')->firstOrFail();
        $payment = Payment::query()->latest('id')->firstOrFail();

        $this->assertSame('ci', $order->market);
        $this->assertSame('XOF', $order->currency);
        $this->assertSame(18900.0, (float) $order->grand_total);
        $this->assertSame('bank_transfer', $payment->provider);
        $this->assertSame('XOF', $payment->currency);
        $this->assertSame(18900.0, (float) $payment->amount);
        $this->assertSame($order->id, $payment->order_id);
        $this->assertSame(route('orders.confirmation', ['number' => $order->number]), $response->json('data.authorization_url'));
    }

    public function test_gift_card_is_deducted_once_from_the_authoritative_total(): void
    {
        [$customer, $address] = $this->returningCustomer();
        [$product, $variant] = $this->productWithVariant();
        $this->cartFor($customer, $product, $variant);

        $giftCard = GiftCard::query()->create([
            'customer_id' => $customer->id,
            'code' => 'GIFT-'.Str::random(8),
            'balance' => 20.00,
            'currency' => 'USD',
            'status' => 'active',
        ]);

        session(['cart_gift_card' => [
            'id' => $giftCard->id,
            'code' => $giftCard->code,
            'amount' => 20.00,
        ]]);

        $this->fakePaystack();
        $this->actingAs($customer, 'customer');

        $response = $this->postJson('/paystack/initialize', [
            'payment_method' => 'card',
            'email' => $customer->email,
            'phone' => '+22500000000',
            'address_id' => $address->id,
            'grand_total' => 1,
            'currency' => 'USD',
        ]);

        $response->assertOk()->assertJsonPath('status', true);

        $order = Order::query()->latest('id')->firstOrFail();
        $payment = Payment::query()->latest('id')->firstOrFail();

        $this->assertSame(6900.0, (float) $order->grand_total);
        $this->assertSame(12000.0, (float) $order->gift_card_amount);
        $this->assertSame(6900.0, (float) $payment->amount);
        $this->assertSame((float) $order->grand_total, (float) $payment->amount);
        $this->assertSame(12000.0, (float) $payment->meta['gift_card_amount']);
        $this->assertSame(0.0, (float) $giftCard->refresh()->balance);
        $this->assertSame('redeemed', $giftCard->status);
    }

    public function test_paystack_initialization_rejects_unsupported_country_without_creating_an_order(): void
    {
        [$customer] = $this->returningCustomer();
        [$product, $variant] = $this->productWithVariant();
        $this->cartFor($customer, $product, $variant);

        $this->fakePaystack(0);
        $this->actingAs($customer, 'customer');

        $response = $this->postJson('/paystack/initialize', [
            'payment_method' => 'card',
            'email' => $customer->email,
            'phone' => '+22500000000',
            'first_name' => 'Test',
            'line1' => '1 Test Street',
            'city' => 'Paris',
            'country' => 'FR',
            'grand_total' => 1,
        ]);

        $response->assertStatus(422)->assertJsonPath('status', false);

        $this->assertDatabaseCount('orders', 1);
        $this->assertDatabaseCount('payments', 0);
    }

    public function test_paystack_initialization_rejects_uae_while_checkout_is_disabled(): void
    {
        [$customer] = $this->returningCustomer();
        [$product, $variant] = $this->productWithVariant();
        $this->cartFor($customer, $product, $variant);

        $uaeAddress = Address::factory()->create([
            'customer_id' => $customer->id,
            'country' => 'AE',
            'state' => 'Dubai',
            'city' => 'Dubai',
            'type' => 'shipping',
        ]);

        $this->fakePaystack(0);
        $this->actingAs($customer, 'customer');

        $response = $this->postJson('/paystack/initialize', [
            'payment_method' => 'card',
            'email' => $customer->email,
            'phone' => '+22500000000',
            'address_id' => $uaeAddress->id,
            'grand_total' => 1,
        ]);

        $response->assertStatus(422)->assertJsonPath('status', false);

        $this->assertDatabaseCount('orders', 1);
        $this->assertDatabaseCount('payments', 0);
    }

    public function test_storefront_quote_endpoint_returns_the_same_authoritative_total(): void
    {
        [$customer, $address] = $this->returningCustomer();
        [$product, $variant] = $this->productWithVariant();
        $this->cartFor($customer, $product, $variant);

        $this->actingAs($customer, 'customer');

        $response = $this->postJson('/pay/cart/quote', [
            'address_id' => $address->id,
            'grand_total' => 1,
        ]);

        $response->assertOk()
            ->assertJsonPath('status', true)
            ->assertJsonPath('data.market', 'ci')
            ->assertJsonPath('data.currency', 'XOF')
            ->assertJsonPath('data.grand_total', 18900)
            ->assertJsonPath('data.fx_snapshot.rate', 600);
    }

    public function test_quote_endpoint_returns_explicit_error_for_unsupported_country(): void
    {
        [$customer] = $this->returningCustomer();
        [$product, $variant] = $this->productWithVariant();
        $this->cartFor($customer, $product, $variant);

        $this->actingAs($customer, 'customer');

        $response = $this->postJson('/pay/cart/quote', [
            'country' => 'FR',
            'city' => 'Paris',
        ]);

        $response->assertStatus(422)
            ->assertJsonPath('status', false)
            ->assertJsonPath('message', 'Unsupported shipping country: FR.');
    }

    public function test_quote_endpoint_keeps_uae_checkout_blocked(): void
    {
        config(['markets.checkout_enabled.uae' => false]);

        [$customer] = $this->returningCustomer();
        [$product, $variant] = $this->productWithVariant();
        $this->cartFor($customer, $product, $variant);

        $this->actingAs($customer, 'customer');

        $response = $this->postJson('/pay/cart/quote', [
            'country' => 'AE',
            'city' => 'Dubai',
        ]);

        $response->assertStatus(422)
            ->assertJsonPath('status', false)
            ->assertJsonPath('message', 'Checkout is not available for this destination yet.');
    }

    public function test_civ_alias_is_normalized_to_ci_before_quote_and_shipping(): void
    {
        [$customer] = $this->returningCustomer();
        [$product, $variant] = $this->productWithVariant();
        $cart = $this->cartFor($customer, $product, $variant);

        $quote = app(CheckoutQuoteService::class)->quote($cart, [
            'country' => 'CIV',
            'city' => 'Abidjan',
        ]);

        $this->assertSame('ci', $quote->market);
        $this->assertSame('CI', $quote->country);
        $this->assertSame('XOF', $quote->currency);
        $this->assertSame(18900.0, $quote->grandTotal);
    }

    public function test_uae_checkout_routes_to_stripe_instead_of_paystack(): void
    {
        config([
            'currency.rates.USD_AED' => 3.6725,
            'markets.checkout_enabled.uae' => true,
            'services.stripe.secret' => 'sk_test_phase_h',
            'services.stripe.webhook_secret' => 'whsec_full_journey',
        ]);
        Http::fake([
            'https://api.stripe.com/v1/checkout/sessions' => Http::response([
                'id' => 'cs_test_uae_checkout',
                'url' => 'https://checkout.stripe.test/session',
            ], 200),
        ]);

        [$customer] = $this->returningCustomer();
        [$product, $variant] = $this->productWithVariant(1);
        $this->cartFor($customer, $product, $variant, 1, 1);

        $uaeAddress = Address::factory()->create([
            'customer_id' => $customer->id,
            'country' => 'AE',
            'state' => 'Dubai',
            'city' => 'Dubai',
            'postal_code' => '00000',
            'type' => 'shipping',
        ]);

        $freight = Mockery::mock(CJFreightService::class);
        $freight->shouldReceive('quote')
            ->once()
            ->withArgs(function (array $destination, array $items): bool {
                $this->assertSame('AE', $destination['country']);
                $this->assertSame('Dubai', $destination['city']);
                $this->assertSame([['quantity' => 1, 'vid' => 'VID-TEST-1']], $items);

                return true;
            })
            ->andReturn([[
                'logisticName' => 'CJE',
                'price' => 12.34,
            ]]);
        $this->app->instance(CJFreightService::class, $freight);
        $this->fakePaystack(0);
        $this->actingAs($customer, 'customer');

        $response = $this->postJson('/paystack/initialize', [
            'payment_method' => 'card',
            'email' => $customer->email,
            'phone' => '+971500000000',
            'address_id' => $uaeAddress->id,
            'country' => 'CI',
            'grand_total' => 1,
            'currency' => 'XOF',
            'market' => 'ci',
            'base_total' => 0.01,
            'fx_rate' => 1,
            'shipping_total' => 0.01,
            'items' => [['variant_id' => $variant->id, 'quantity' => 1, 'unit_price' => 0.01]],
        ]);

        $response->assertOk()
            ->assertJsonPath('status', true)
            ->assertJsonPath('data.reference', 'cs_test_uae_checkout');

        $this->assertDatabaseCount('orders', 2);
        $order = Order::query()->latest('id')->firstOrFail();
        $payment = Payment::query()->latest('id')->firstOrFail();
        $this->assertSame('uae', $order->market);
        $this->assertSame('AED', $order->currency);
        $this->assertSame(45.32, (float) $order->shipping_total);
        $this->assertSame(109.22, (float) $order->grand_total);
        $this->assertSame((float) $order->grand_total, (float) $payment->amount);
        $this->assertSame($order->currency, $payment->currency);
        $this->assertDatabaseHas('payments', [
            'provider' => 'stripe',
            'provider_reference' => 'cs_test_uae_checkout',
            'currency' => 'AED',
        ]);
        Http::assertSent(fn ($request) => $request->url() === 'https://api.stripe.com/v1/checkout/sessions'
            && $request['line_items[0][price_data][currency]'] === 'aed'
            && $request['line_items[0][price_data][unit_amount]'] === 10922);

        $eventPayload = json_encode([
            'id' => 'evt_full_uae_journey',
            'type' => 'checkout.session.completed',
            'data' => ['object' => [
                'id' => $payment->provider_reference,
                'mode' => 'payment',
                'status' => 'complete',
                'payment_status' => 'paid',
                'currency' => 'aed',
                'amount_total' => 10922,
                'client_reference_id' => (string) $payment->id,
                'metadata' => [
                    'payment_id' => (string) $payment->id,
                    'order_number' => $order->number,
                ],
            ]],
        ], JSON_THROW_ON_ERROR);
        $timestamp = (string) time();
        $signature = hash_hmac('sha256', $timestamp.'.'.$eventPayload, 'whsec_full_journey');

        $this->call('POST', route('stripe.webhook'), [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_STRIPE_SIGNATURE' => 't='.$timestamp.',v1='.$signature,
        ], $eventPayload)->assertOk();

        $this->assertDatabaseHas('payments', ['id' => $payment->id, 'status' => 'paid']);
        $this->assertDatabaseHas('orders', [
            'id' => $order->id,
            'payment_status' => 'paid',
            'status' => 'paid',
        ]);
    }

    public function test_new_inline_ae_address_is_preserved_and_uses_uae_stripe_checkout(): void
    {
        config([
            'currency.rates.USD_AED' => 3.6725,
            'markets.checkout_enabled.uae' => true,
            'services.stripe.secret' => 'sk_test_phase_h',
            'services.stripe.webhook_secret' => 'whsec_full_journey',
        ]);
        Http::fake([
            'https://api.stripe.com/v1/checkout/sessions' => Http::response([
                'id' => 'cs_test_inline_ae',
                'url' => 'https://checkout.stripe.test/session',
            ], 200),
        ]);

        [$customer] = $this->returningCustomer();
        [$product, $variant] = $this->productWithVariant(1);
        $this->cartFor($customer, $product, $variant, 1, 1);

        $freight = Mockery::mock(CJFreightService::class);
        $freight->shouldReceive('quote')
            ->once()
            ->withArgs(fn (array $destination): bool => $destination['country'] === 'AE')
            ->andReturn([['logisticName' => 'CJE', 'price' => 12.34]]);
        $this->app->instance(CJFreightService::class, $freight);
        $this->fakePaystack(0);
        $this->actingAs($customer, 'customer');
        session()->put(\App\Support\StorefrontMarket::SESSION_KEY, 'CI');

        $response = $this->postJson('/paystack/initialize?country=CI', [
            'payment_method' => 'card',
            'email' => $customer->email,
            'phone' => '+971500000000',
            'first_name' => 'UAE',
            'last_name' => 'Customer',
            'line1' => 'Dubai address',
            'city' => 'Dubai',
            'state' => 'Dubai',
            'postal_code' => '00000',
            'country' => 'AE',
        ]);

        $response->assertOk()
            ->assertJsonPath('status', true)
            ->assertJsonPath('data.reference', 'cs_test_inline_ae');

        $order = Order::query()->latest('id')->firstOrFail();
        $payment = Payment::query()->latest('id')->firstOrFail();
        $this->assertSame('AE', $order->shippingAddress->country);
        $this->assertSame('uae', $order->market);
        $this->assertSame('AED', $order->currency);
        $this->assertSame('stripe', $payment->provider);
        $this->assertSame($order->grand_total, $payment->amount);
        Http::assertSent(fn ($request) => $request->url() === 'https://api.stripe.com/v1/checkout/sessions'
            && $request['line_items[0][price_data][currency]'] === 'aed');
    }

    public function test_uae_order_money_snapshot_persists_without_enabling_checkout(): void
    {
        config(['currency.rates.USD_AED' => 3.6725]);

        [$customer, $address] = $this->returningCustomer();
        [$product, $variant] = $this->productWithVariant(1);
        $cart = $this->cartFor($customer, $product, $variant, 1, 1);
        $this->fakeCjFreight([['logisticName' => 'CJE', 'price' => 12.34]]);

        $quote = app(CheckoutQuoteService::class)->quote($cart, ['country' => 'AE', 'city' => 'Dubai']);
        $snapshot = app(OrderMoneySnapshot::class)->fromQuote($quote);

        $order = Order::factory()->create(array_merge($snapshot, [
            'customer_id' => $customer->id,
            'shipping_address_id' => $address->id,
            'billing_address_id' => $address->id,
        ]));

        $this->assertSame('uae', $order->market);
        $this->assertSame('USD', $order->base_currency);
        $this->assertSame('AED', $order->currency);
        $this->assertSame(3.6725, (float) $order->fx_rate_used);
        $this->assertSame('config', $order->fx_rate_source);
        $this->assertNotNull($order->fx_captured_at);
    }

    public function test_order_snapshot_keeps_captured_fx_after_configuration_changes(): void
    {
        [$customer, $address] = $this->returningCustomer();
        [$product, $variant] = $this->productWithVariant();
        $cart = $this->cartFor($customer, $product, $variant);

        $snapshot = app(OrderMoneySnapshot::class)->fromQuote(
            app(CheckoutQuoteService::class)->quote($cart, ['country' => 'CI', 'city' => 'Abidjan'])
        );
        $order = Order::factory()->create(array_merge($snapshot, [
            'customer_id' => $customer->id,
            'shipping_address_id' => $address->id,
            'billing_address_id' => $address->id,
        ]));

        config(['currency.rates.USD_XOF' => 700]);
        $order->refresh();

        $this->assertSame(600.0, (float) $order->fx_rate_used);
        $this->assertSame(18900.0, (float) $order->grand_total);
    }

    public function test_historical_order_without_money_snapshot_fields_still_loads(): void
    {
        $order = Order::factory()->create([
            'market' => null,
            'base_currency' => null,
            'base_total' => null,
            'fx_rate_used' => null,
            'fx_rate_source' => null,
            'fx_captured_at' => null,
        ]);

        $order->refresh();

        $this->assertNull($order->market);
        $this->assertNull($order->base_currency);
        $this->assertNull($order->fx_rate_used);
    }

    public function test_quote_applies_existing_first_order_discount_in_the_market_currency(): void
    {
        $customer = Customer::factory()->create();
        [$product, $variant] = $this->productWithVariant();
        $cart = $this->cartFor($customer, $product, $variant);

        $quote = app(CheckoutQuoteService::class)->quote($cart, [
            'country' => 'CI',
            'city' => 'Abidjan',
        ], $customer);

        $this->assertSame('first_order', $quote->discountSource);
        $this->assertSame(1890.0, $quote->discountTotal);
        $this->assertSame(17010.0, $quote->grandTotal);
        $this->assertSame('XOF', $quote->discountSnapshot['currency']);
        $this->assertSame(1890.0, (float) $quote->discountSnapshot['discount_total']);
    }

    public function test_uae_cart_shows_the_delivery_fee_checkout_charges(): void
    {
        config(['currency.rates.USD_AED' => 3.6725]);
        MarketSetting::query()->updateOrCreate(['market' => 'uae'], ['shipping_flat_fee' => 2.7229, 'free_shipping_threshold' => 40.57]);
        [$customer] = $this->returningCustomer();
        [$product, $variant] = $this->productWithVariant(1);
        $product->update(['uae_price' => 74.5]);
        $item = $this->cartFor($customer, $product, $variant, 1, 1)->items->first();
        $this->fakeCjFreight([['logisticName' => 'CJE', 'price' => 12.34]], 2);
        $this->actingAs($customer, 'customer');

        foreach ([1 => 10, 2 => 0] as $quantity => $fee) {
            $item->update(['quantity' => $quantity]);
            $this->app->forgetScopedInstances();
            $this->withSession([StorefrontMarket::SESSION_KEY => 'AE'])->get('/cart')->assertOk()
                ->assertInertia(fn (Assert $page) => $page
                    ->where('shipping', $fee)
                    ->where('free_shipping_threshold', 148.99));
        }
    }
}

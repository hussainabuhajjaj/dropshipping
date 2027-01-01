<?php

declare(strict_types=1);

namespace Tests\Feature\Api\Mobile\V1;

use App\Domain\Fulfillment\Services\CJFreightService;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Customer;
use App\Models\MobileTranslation;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Product;
use App\Models\ProductVariant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Mockery;
use Tests\TestCase;

class MobileUaeStripeCheckoutTest extends TestCase
{
    use RefreshDatabase;

    private const GUEST = 'gst_mobile_guest';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'markets.uae_enabled' => true,
            'markets.checkout_enabled.uae' => true,
            'currency.rates.USD_AED' => 3.6725,
            'services.stripe.secret' => 'sk_test_mobile',
        ]);
    }

    private function uaeCart(?Customer $customer): void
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

        $product = Product::query()->create([
            'available_uae' => true,
            'slug' => 'mobile-uae-'.Str::random(8),
            'name' => 'Mobile UAE Product',
            'status' => 'active',
            'currency' => 'USD',
            'cost_price' => 10.0,
            'selling_price' => 26.10,
            'default_fulfillment_provider_id' => 1,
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
            'metadata' => ['cj_vid' => 'VID-MOBILE-1'],
        ]);
        $cart = Cart::query()->create($customer ? ['user_id' => $customer->id] : ['visitor_id' => self::GUEST]);
        CartItem::query()->create([
            'cart_id' => $cart->id,
            'product_id' => $product->id,
            'variant_id' => $variant->id,
            'fulfillment_provider_id' => 1,
            'quantity' => 1,
        ]);

        $freight = Mockery::mock(CJFreightService::class);
        $freight->shouldReceive('quote')->andReturn([['logisticName' => 'CJE', 'price' => 12.34]]);
        $this->app->instance(CJFreightService::class, $freight);
    }

    private function confirmUaeOrder(Customer $customer): Order
    {
        $this->postJson('/api/mobile/v1/checkout/confirm?country=AE', [
            'email' => $customer->email,
            'phone' => '+971500000000',
            'first_name' => 'Test',
            'line1' => '1 Test Street',
            'city' => 'Dubai',
            'state' => 'Dubai',
            'postal_code' => '00000',
            'country' => 'AE',
            'payment_method' => 'card',
        ])->assertCreated();

        return Order::query()->latest('id')->firstOrFail();
    }

    public function test_mobile_uae_order_pays_through_stripe_web_checkout_and_returns_to_the_app(): void
    {
        Http::fake([
            'https://api.stripe.com/v1/checkout/sessions' => Http::response([
                'id' => 'cs_test_mobile',
                'url' => 'https://checkout.stripe.test/mobile',
            ]),
        ]);
        $customer = Customer::factory()->create(['email_verified_at' => now()]);
        Sanctum::actingAs($customer);
        $this->uaeCart($customer);

        $order = $this->confirmUaeOrder($customer);
        $this->assertSame('uae', $order->market);
        $this->assertSame('AED', $order->currency);
        $this->assertSame('stripe', Payment::query()->where('order_id', $order->id)->value('provider'));

        $this->postJson('/api/mobile/v1/payments/initialize?country=AE', [
            'order_number' => $order->number,
            'method' => 'card',
        ])->assertOk()
            ->assertJsonPath('data.checkout_url', 'https://checkout.stripe.test/mobile')
            ->assertJsonPath('data.reference', 'cs_test_mobile')
            ->assertJsonPath('data.provider', 'stripe');

        $payment = Payment::query()->where('order_id', $order->id)->sole();
        $this->assertSame('cs_test_mobile', $payment->provider_reference);
        $this->get(route('stripe.checkout.mobile-return', ['cancelled' => 1]))->assertRedirect();
        $this->assertSame(1, Cart::query()->where('user_id', $customer->id)->sole()->items()->count());
        Http::assertSent(fn ($request) => str_starts_with($request->url(), 'https://api.stripe.com/v1/checkout/sessions')
            && str_starts_with((string) $request['success_url'], route('stripe.checkout.mobile-return').'?session_id=')
            && $request['line_items[0][price_data][currency]'] === 'aed');

        Http::fake([
            'https://api.stripe.com/v1/checkout/sessions/cs_test_mobile' => Http::response([
                'id' => 'cs_test_mobile',
                'status' => 'complete',
                'payment_status' => 'paid',
                'mode' => 'payment',
                'currency' => 'aed',
                'amount_total' => (int) round((float) $payment->amount * 100),
                'client_reference_id' => (string) $payment->id,
                'metadata' => ['payment_id' => (string) $payment->id, 'order_number' => $order->number],
            ]),
        ]);

        $location = $this->get(route('stripe.checkout.mobile-return', ['session_id' => 'cs_test_mobile']))
            ->assertRedirect()
            ->headers->get('Location');

        $this->assertStringStartsWith('simbazu://payment-return?', $location);
        $this->assertStringContainsString('status=success', $location);
        $this->assertStringContainsString('order_number='.$order->number, $location);
        $this->assertSame('paid', $payment->refresh()->status);
        $this->assertSame('paid', $order->refresh()->payment_status);
        $this->assertFalse(Cart::query()->where('user_id', $customer->id)->exists());

        $this->postJson('/api/mobile/v1/payments/verify?country=AE', [
            'reference' => 'cs_test_mobile',
            'provider' => 'stripe',
        ])->assertOk()->assertJsonPath('data.is_paid', true);
    }

    public function test_cancelled_or_unknown_stripe_return_never_marks_anything_paid(): void
    {
        $location = $this->get(route('stripe.checkout.mobile-return', ['cancelled' => 1]))
            ->assertRedirect()
            ->headers->get('Location');

        $this->assertSame('simbazu://payment-return?status=cancelled', $location);

        $location = $this->get(route('stripe.checkout.mobile-return', ['session_id' => 'cs_unknown']))
            ->headers->get('Location');
        $this->assertSame('simbazu://payment-return?status=failed', $location);
    }

    public function test_mobile_translations_serve_arabic_for_the_uae_market_only(): void
    {
        $arabic = json_decode((string) file_get_contents(resource_path('lang/ar.json')), true)['Cart'];
        // An app key registered but never translated must not hide the file translation.
        MobileTranslation::query()->create(['locale' => 'ar', 'key' => 'Cart', 'value' => 'Cart']);

        // CI first: App::setLocale() also rewrites config('app.locale') for later requests in this test.
        $ci = $this->getJson('/api/mobile/v1/translations?locale=ar&country=CI')->assertOk();
        $this->assertNotSame('ar', $ci->json('data.locale'));
        $this->assertNotSame($arabic, $ci->json('data.translations.Cart'));

        $this->getJson('/api/mobile/v1/translations?locale=ar&country=AE')
            ->assertOk()
            ->assertJsonPath('data.locale', 'ar')
            ->assertJsonPath('data.translations.Cart', $arabic);
    }

    public function test_english_app_text_never_falls_back_to_french(): void
    {
        config(['app.fallback_locale' => 'fr']);
        $french = json_decode((string) file_get_contents(resource_path('lang/fr.json')), true);

        $english = $this->getJson('/api/mobile/v1/translations?locale=en&country=AE')
            ->assertOk()->assertJsonPath('data.locale', 'en')->json('data.translations');
        $this->assertNotSame('Search', $french['Search']);
        $this->assertNotContains($french['Search'], $english);
    }

    public function test_welcome_slides_follow_the_shopping_country(): void
    {
        foreach (['fr' => 'Bonjour', 'en' => 'Hello', 'en-ae' => 'Hello UAE', 'ar' => 'هلا'] as $locale => $title) {
            \App\Models\MobileOnboardingSetting::query()->create([
                'locale' => $locale, 'enabled' => true, 'slides' => [['key' => 'a', 'title' => $title, 'body' => 'x']],
            ]);
        }

        foreach ([['en', 'AE', 'Hello UAE'], ['ar', 'AE', 'هلا'], ['fr', 'CI', 'Bonjour'], ['en', 'CI', 'Hello']] as [$locale, $country, $title]) {
            $this->getJson("/api/mobile/v1/onboarding?locale={$locale}&country={$country}")
                ->assertOk()->assertJsonPath('data.slides.0.title', $title);
        }
    }

    public function test_app_page_visits_are_recorded_without_a_session(): void
    {
        $this->postJson('/api/mobile/v1/analytics/visit?country=AE', ['visitor_key' => 'visitor-app-test', 'screen' => 'home'])
            ->assertOk()
            ->assertJsonPath('data.tracked', true);
    }

    public function test_mobile_language_preferences_follow_the_market_and_keep_uae_apart_from_ci(): void
    {
        // CI first: App::setLocale() also rewrites config('app.locale') for later requests in this test.
        $this->getJson('/api/mobile/v1/preferences/lookups?country=CI')
            ->assertOk()
            ->assertJsonPath('data.languages', ['en', 'fr']);

        $this->getJson('/api/mobile/v1/preferences/lookups?country=AE')
            ->assertOk()
            ->assertJsonPath('data.languages', ['ar', 'en']);

        $customer = Customer::factory()->create(['email_verified_at' => now(), 'locale' => 'fr', 'preferred_language' => 'fr']);
        Sanctum::actingAs($customer);

        $this->patchJson('/api/mobile/v1/preferences?country=AE', ['language' => 'ar'])
            ->assertOk()
            ->assertJsonPath('data.language', 'ar');

        $customer->refresh();
        $this->assertSame('ar', data_get($customer->market_preferences, 'uae.locale'));
        $this->assertSame('fr', $customer->locale);
        $this->assertSame('fr', $customer->preferred_language);

        $this->patchJson('/api/mobile/v1/preferences?country=AE', ['language' => 'fr'])
            ->assertStatus(422);
    }

    public function test_cart_minimum_message_uses_the_market_currency(): void
    {
        $customer = Customer::factory()->create(['email_verified_at' => now()]);
        Sanctum::actingAs($customer);
        $this->uaeCart($customer);
        (new \App\Models\SiteSetting())->forceFill(['min_cart_total' => 500, 'min_cart_total_enabled' => true])->save();

        $minimum = $this->getJson('/api/mobile/v1/cart?country=AE')
            ->assertOk()
            ->json('data.minimum_cart_requirement');

        $this->assertFalse($minimum['passes']);
        $this->assertStringContainsString('1,836.25', $minimum['message']);
        $this->assertStringNotContainsString('$', $minimum['message']);
    }

    public function test_app_login_keeps_the_guest_cart_and_shows_the_account_cart(): void
    {
        $customer = Customer::factory()->create(['password' => bcrypt('Secret123!')]);
        $this->uaeCart($customer);
        // Turn the ready-made cart into a guest cart with a coupon, next to another visitor's cart.
        Cart::query()->where('user_id', $customer->id)->update([
            'user_id' => null, 'visitor_id' => 'gst_mine', 'applied_coupon_code' => 'AHLAN10',
        ]);
        $stranger = Cart::query()->create(['visitor_id' => 'gst_other']);

        $token = $this->withHeader('X-Guest-Token', 'gst_mine')
            ->postJson('/api/mobile/v1/auth/login?country=AE', ['email' => $customer->email, 'password' => 'Secret123!'])
            ->assertOk()->json('data.token');

        // A real token, not Sanctum::actingAs, which would hide a route that ignores the login.
        $this->app['auth']->forgetGuards();
        $this->app['auth']->shouldUse('web');
        $this->withHeader('X-Guest-Token', 'gst_mine')->withToken($token)
            ->getJson('/api/mobile/v1/cart?country=AE')
            ->assertOk()->assertJsonCount(1, 'data.lines');

        $this->assertSame('AHLAN10', Cart::query()->where('user_id', $customer->id)->sole()->applied_coupon_code);
        $this->assertNull(Cart::query()->where('visitor_id', 'gst_mine')->first());

        // Without a guest token, signing in must not pick up someone else's cart.
        $this->flushHeaders();
        $other = Customer::factory()->create(['password' => bcrypt('Secret123!')]);
        $this->postJson('/api/mobile/v1/auth/login?country=AE', ['email' => $other->email, 'password' => 'Secret123!'])->assertOk();
        $this->assertModelExists($stranger);
    }

    private function guestConfirm(array $overrides = [])
    {
        return $this->withHeader('X-Guest-Token', self::GUEST)->postJson('/api/mobile/v1/checkout/confirm', [
            'email' => 'Guest@Example.com', 'phone' => '+971501234567', 'first_name' => 'Noor', 'last_name' => 'Ali',
            'line1' => '1 Test Street', 'city' => 'Dubai', 'country' => 'AE', 'payment_method' => 'card',
            ...$overrides,
        ]);
    }

    public function test_uae_guest_orders_and_pays_in_the_app_without_an_account(): void
    {
        Http::fake(['https://api.stripe.com/v1/checkout/sessions' => Http::response([
            'id' => 'cs_test_guest', 'url' => 'https://checkout.stripe.test/guest',
        ])]);
        $this->uaeCart(null);

        $quoted = $this->withHeader('X-Guest-Token', self::GUEST)
            ->postJson('/api/mobile/v1/checkout/preview', ['country' => 'AE'])->assertOk()->json('data.total');
        $this->guestConfirm()->assertCreated();

        $order = Order::query()->sole();
        $this->assertNull($order->customer_id);
        $this->assertTrue($order->is_guest);
        $this->assertSame('Noor Ali', $order->guest_name);
        $this->assertSame('+971501234567', $order->guest_phone);
        $this->assertEqualsWithDelta((float) $quoted, (float) $order->grand_total, 0.001);

        // Knowing the number alone is not enough to open or read someone's order.
        foreach ([[], ['email' => 'other@example.com']] as $customer) {
            $this->postJson('/api/mobile/v1/payments/initialize', [
                'order_number' => $order->number, 'method' => 'card', 'customer' => $customer,
            ])->assertNotFound();
            $this->postJson('/api/mobile/v1/payments/verify', ['order_number' => $order->number, ...$customer])->assertNotFound();
        }

        $this->postJson('/api/mobile/v1/payments/initialize', [
            'order_number' => $order->number, 'method' => 'card', 'customer' => ['email' => 'guest@example.com'],
        ])->assertOk()->assertJsonPath('data.checkout_url', 'https://checkout.stripe.test/guest');
        $this->postJson('/api/mobile/v1/payments/verify', ['order_number' => $order->number, 'email' => 'guest@example.com'])
            ->assertOk()->assertJsonPath('data.is_paid', false);
    }

    public function test_app_guest_checkout_is_refused_outside_the_uae_without_a_cart_or_with_an_expired_login(): void
    {
        $this->uaeCart(null);

        $this->guestConfirm(['country' => 'CI', 'phone' => '+2250102030405'])->assertUnauthorized();
        $this->guestConfirm(['phone' => 'call me'])->assertStatus(422);
        $this->withHeader('Authorization', 'Bearer 1|expired');
        $this->guestConfirm()->assertUnauthorized();
        $this->flushHeaders();
        $this->postJson('/api/mobile/v1/checkout/preview', ['country' => 'AE'])->assertUnauthorized();

        config(['markets.checkout_enabled.uae' => false]);
        $this->guestConfirm()->assertUnauthorized();
        $this->assertDatabaseCount('orders', 0);
    }

    public function test_app_guest_cannot_open_a_customers_order(): void
    {
        $customer = Customer::factory()->create(['email_verified_at' => now()]);
        Sanctum::actingAs($customer);
        $this->uaeCart($customer);
        $order = $this->confirmUaeOrder($customer);
        $this->app['auth']->forgetGuards();

        $this->withHeader('X-Guest-Token', self::GUEST)->postJson('/api/mobile/v1/payments/initialize', [
            'order_number' => $order->number, 'method' => 'card', 'customer' => ['email' => $customer->email],
        ])->assertNotFound();
    }
}

<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Common\Models\Address;
use App\Domain\Fulfillment\Services\CJFreightService;
use App\Http\Middleware\TrackStorefrontVisit;
use App\Infrastructure\Payments\Paystack\PaystackService;
use App\Models\Cart;
use App\Models\Coupon;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Notifications\OrderStatusChanged;
use App\Notifications\Orders\InTransitNotification;
use App\Services\Analytics\VisitTrackingService;
use App\Support\StorefrontMarket;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Mockery;
use Tests\TestCase;

class GuestCheckoutUaeTest extends TestCase
{
    use RefreshDatabase;

    private const VISITOR = 'gst_guest_checkout';

    private const EMAIL = 'guest+dubai@example.com';

    private int $stripeSessions = 0;

    /** What Stripe answers when asked to close an earlier payment page. */
    private int $expireStatus = 200;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware(TrackStorefrontVisit::class);
        config([
            'markets.uae_enabled' => true,
            'markets.checkout_enabled.uae' => true,
            'currency.rates.USD_AED' => 3.6725,
            'services.stripe.secret' => 'sk_test_guest',
            'services.stripe.webhook_secret' => 'whsec_guest',
        ]);

        Http::fake([
            'https://api.stripe.com/v1/checkout/sessions' => function () {
                $id = 'cs_test_'.(++$this->stripeSessions);

                return Http::response(['id' => $id, 'url' => 'https://checkout.stripe.com/'.$id]);
            },
            'https://api.stripe.com/v1/checkout/sessions/*/expire' => fn () => Http::response([], $this->expireStatus),
            'https://api.stripe.com/v1/checkout/sessions/*' => Http::response(['status' => 'complete']),
        ]);

        $freight = Mockery::mock(CJFreightService::class);
        $freight->shouldReceive('quote')->andReturn([['logisticName' => 'CJE', 'price' => 12.34]]);
        $this->app->instance(CJFreightService::class, $freight);

        $paystack = Mockery::mock(PaystackService::class);
        $paystack->shouldNotReceive('initializeTransaction');
        $this->app->instance(PaystackService::class, $paystack);
    }

    public function test_guest_pays_gets_the_email_and_tracks_the_order(): void
    {
        $this->guestCart();

        $this->shopFrom('AE')->get('/checkout')->assertRedirect(route('pay.index', ['type' => 'cart']));
        $this->shopFrom('AE')->get('/pay/cart')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Payments/Index')
            ->where('customer', null)
            ->where('initialCountry', 'AE')
            ->where('summery.currency', 'AED'));
        $quoted = $this->shopFrom('AE')->postJson('/pay/cart/quote', ['country' => 'AE', 'city' => 'Dubai'])
            ->assertOk()->json('data.grand_total');

        $this->pay()->assertOk()->assertJsonPath('data.authorization_url', 'https://checkout.stripe.com/cs_test_1');

        $order = Order::query()->sole();
        $this->assertNull($order->customer_id);
        $this->assertTrue($order->is_guest);
        $this->assertSame('Noor Ali', $order->guest_name);
        $this->assertSame('+971501234567', $order->guest_phone);
        $this->assertSame('AED', $order->currency);
        $this->assertEqualsWithDelta((float) $quoted, (float) $order->grand_total, 0.001);

        // Confirmed by Stripe alone, as when the shopper closes the browser after paying.
        $this->stripeConfirms(Payment::query()->sole());

        $this->assertSame('paid', $order->refresh()->payment_status);
        $this->assertDatabaseCount('cart_items', 0);

        $mails = collect(app('mailer')->getSymfonyTransport()->messages())
            ->map(fn ($sent) => $sent->getOriginalMessage())
            ->filter(fn ($mail) => $mail->getTo()[0]->getAddress() === self::EMAIL);
        $confirmation = $mails->first(fn ($mail) => str_contains((string) $mail->getSubject(), "We've received your order"));
        $receipt = $mails->first(fn ($mail) => str_contains((string) $mail->getSubject(), 'Payment Receipt'));
        foreach ([$confirmation, $receipt] as $mail) {
            $this->assertNotNull($mail);
            $this->assertStringContainsString('AED '.number_format((float) $order->grand_total, 2), (string) $mail->getHtmlBody());
            $this->assertStringNotContainsString('XOF', (string) $mail->getHtmlBody());
        }

        $this->assertStringContainsString('guest%2Bdubai', $order->trackingPageUrl());
        $this->shopFrom('AE')->get(Str::after($order->trackingPageUrl(), url('/')))
            ->assertInertia(fn (Assert $page) => $page
                ->where('tracking.order_number', $order->number)
                ->where('tracking.payment_status', 'paid'));
    }

    public function test_ivory_coast_still_needs_an_account(): void
    {
        $this->guestCart();

        $this->shopFrom('CI')->get('/checkout')->assertRedirect(route('login'));
        $this->shopFrom('CI')->get('/pay/cart')->assertRedirect(route('login'));

        foreach (['CI', 'AE'] as $browsing) {
            $this->shopFrom($browsing)->postJson('/pay/cart/quote', ['country' => 'CI'])->assertUnauthorized();
            $this->pay(['country' => 'CI', 'phone' => '+2250102030405'], $browsing)->assertUnauthorized();
        }
        $this->assertDatabaseCount('orders', 0);
    }

    public function test_guest_checkout_stays_closed_while_uae_checkout_is_off(): void
    {
        config(['markets.checkout_enabled.uae' => false]);
        $this->guestCart();

        $this->shopFrom('AE')->get('/pay/cart')->assertRedirect(route('login'));
        $this->pay()->assertStatus(422);
        $this->assertDatabaseCount('orders', 0);
    }

    public function test_guest_cannot_use_another_guests_address_or_a_made_up_phone(): void
    {
        $this->guestCart();
        $address = Address::factory()->create(['customer_id' => null, 'country' => 'AE', 'phone' => '+971509999999']);

        $this->shopFrom('AE')->postJson('/pay/cart/quote', ['country' => 'AE', 'address_id' => $address->id])
            ->assertJsonValidationErrorFor('address_id');
        $this->pay(['address_id' => $address->id])->assertStatus(422)->assertJsonPath('errors.address_id.0', fn ($error) => $error !== null);
        $this->pay(['phone' => 'call me'])->assertStatus(422);

        $this->assertSame('+971509999999', $address->refresh()->phone);
        $this->assertDatabaseCount('orders', 0);
    }

    public function test_once_only_code_is_refused_for_the_same_email_or_phone(): void
    {
        $this->guestCart();
        $coupon = $this->ahlan();
        $this->earlierOrder(['email' => 'First@Example.com', 'guest_phone' => '050 123-4567', 'payment_status' => 'paid']);

        foreach ([
            ['email' => 'first@example.com', 'phone' => '+971507654321'],
            ['email' => 'other@example.com', 'phone' => '+971 50 123 4567'],
        ] as $contact) {
            $this->withSession(['cart_coupon' => ['id' => $coupon->id, 'code' => $coupon->code]]);
            $this->shopFrom('AE')->get('/pay/cart')->assertOk();
            $this->assertCodeRefused($this->pay($contact));
            $this->assertNull(session('cart_coupon'));
        }
        $this->assertDatabaseCount('orders', 1);

        // The code was removed, so paying again works at full price.
        $this->pay(['email' => 'first@example.com'])->assertOk();
        $this->assertSame(0.0, (float) Order::query()->latest('id')->first()->discount_total);

        // Someone new still gets the discount.
        $this->withSession(['cart_coupon' => ['id' => $coupon->id, 'code' => $coupon->code]]);
        $this->pay(['email' => 'new@example.com', 'phone' => '+971507654321'])->assertOk();
        $this->assertGreaterThan(0, (float) Order::query()->latest('id')->first()->discount_total);
    }

    public function test_signed_in_customer_cannot_reuse_a_code_first_used_as_a_guest(): void
    {
        $coupon = $this->ahlan();
        $customer = Customer::factory()->create(['phone' => '0501234567']);
        $this->guestCart()->update(['user_id' => $customer->id, 'visitor_id' => null]);
        $this->earlierOrder(['email' => 'guest@example.com', 'guest_phone' => '+971501234567', 'payment_status' => 'paid']);
        $this->actingAs($customer, 'customer');

        $this->withSession(['cart_coupon' => ['id' => $coupon->id, 'code' => $coupon->code]]);
        $this->shopFrom('AE')->get('/pay/cart')->assertOk();
        $this->assertCodeRefused($this->pay(['email' => $customer->email, 'phone' => '+971507654321']));
        $this->assertDatabaseCount('orders', 1);
    }

    public function test_only_one_open_payment_page_can_hold_a_once_only_code(): void
    {
        $this->guestCart();
        $coupon = $this->ahlan();
        $payWithCode = function () use ($coupon) {
            $this->withSession(['cart_coupon' => ['id' => $coupon->id, 'code' => $coupon->code]]);

            return $this->pay();
        };

        $payWithCode()->assertOk();
        // Leaving Stripe without paying must not burn the code.
        $payWithCode()->assertOk();
        Http::assertSent(fn ($request) => $request->url() === 'https://api.stripe.com/v1/checkout/sessions/cs_test_1/expire');

        // Stripe cannot close a page that was already paid.
        $this->expireStatus = 400;
        $this->assertCodeRefused($payWithCode());
        $this->assertDatabaseCount('orders', 2);
    }

    public function test_guest_orders_join_an_account_only_after_its_email_is_verified(): void
    {
        $order = $this->earlierOrder(['email' => 'shopper@example.com']);
        $customer = Customer::factory()->create(['email' => 'shopper@example.com', 'email_verified_at' => null]);
        $this->assertNull($order->refresh()->customer_id);

        $customer->markEmailAsVerified();
        $this->assertSame($customer->id, $order->refresh()->customer_id);
    }

    public function test_uae_guests_are_emailed_delivery_updates_and_ivory_coast_guests_are_not(): void
    {
        Notification::fake();

        $this->earlierOrder(['market' => 'ci', 'currency' => 'XOF'], 'CI')->updateCustomerStatus('dispatched');
        Notification::assertNothingSent();

        $order = $this->earlierOrder(['email' => self::EMAIL]);
        $order->updateCustomerStatus('dispatched');
        Notification::assertSentOnDemand(OrderStatusChanged::class, function ($notification, $channels, $notifiable): bool {
            $this->assertStringContainsString('Noor', $notification->toMail($notifiable)->greeting);

            return $notifiable->routes['mail'] === self::EMAIL;
        });

        // The supplier repeats its messages: each step is emailed once and the status never goes back.
        foreach (['in_transit', 'dispatched', 'in_transit'] as $status) {
            $order->updateCustomerStatus($status);
        }
        $this->assertSame('in_transit', $order->refresh()->customer_status);
        Notification::assertSentOnDemandTimes(OrderStatusChanged::class, 1);
        Notification::assertSentOnDemandTimes(InTransitNotification::class, 1);

        $order->updateCustomerStatus('delivered');
        Notification::assertSentOnDemandTimes(OrderStatusChanged::class, 2);
    }

    private function shopFrom(string $country): static
    {
        $this->app->forgetScopedInstances();

        return $this->withCredentials()
            ->withCookie(VisitTrackingService::WEBSITE_COOKIE, self::VISITOR)
            ->withSession([StorefrontMarket::SESSION_KEY => $country]);
    }

    private function pay(array $overrides = [], string $browsing = 'AE')
    {
        return $this->shopFrom($browsing)->postJson('/paystack/initialize', [
            'payment_method' => 'card',
            'address_id' => null,
            'email' => self::EMAIL,
            'phone' => '+971501234567',
            'first_name' => 'Noor',
            'last_name' => 'Ali',
            'line1' => '1 Test Street',
            'city' => 'Dubai',
            'state' => 'Dubai',
            'country' => 'AE',
            ...$overrides,
        ]);
    }

    private function assertCodeRefused($response): void
    {
        $message = 'This code was already used with this email or phone number, so we removed it. Please check the new total and pay again.';

        // The UAE store answers in Arabic unless the shopper picks English.
        $this->assertContains($response->assertStatus(422)->json('message'), [$message, __($message, [], 'ar')]);
    }

    private function stripeConfirms(Payment $payment): void
    {
        $payload = json_encode([
            'id' => 'evt_guest',
            'type' => 'checkout.session.completed',
            'data' => ['object' => [
                'id' => $payment->provider_reference,
                'mode' => 'payment',
                'status' => 'complete',
                'payment_status' => 'paid',
                'currency' => 'aed',
                'amount_total' => (int) round((float) $payment->amount * 100),
                'client_reference_id' => (string) $payment->id,
                'metadata' => ['payment_id' => (string) $payment->id, 'order_number' => $payment->order->number],
            ]],
        ], JSON_THROW_ON_ERROR);
        $time = (string) time();

        $this->call('POST', route('stripe.webhook'), [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_STRIPE_SIGNATURE' => 't='.$time.',v1='.hash_hmac('sha256', $time.'.'.$payload, 'whsec_guest'),
        ], $payload)->assertOk();
    }

    private function ahlan(): Coupon
    {
        return Coupon::create([
            'code' => 'AHLAN10', 'type' => 'percent', 'amount' => 10, 'is_active' => true,
            'applicable_to' => 'all', 'market' => 'uae', 'is_one_time_per_customer' => true,
        ]);
    }

    private function earlierOrder(array $attributes = [], string $country = 'AE'): Order
    {
        $address = Address::factory()->create(['customer_id' => null, 'country' => $country, 'phone' => '+971500000001']);

        return Order::createWithGeneratedNumber([
            'email' => 'earlier@example.com', 'is_guest' => true, 'guest_name' => 'Noor Ali',
            'status' => 'pending', 'payment_status' => 'pending', 'market' => 'uae', 'currency' => 'AED',
            'subtotal' => 50, 'grand_total' => 50, 'coupon_code' => 'AHLAN10', 'discount_source' => 'coupon',
            'shipping_address_id' => $address->id, 'billing_address_id' => $address->id, 'placed_at' => now(),
            ...$attributes,
        ]);
    }

    private function guestCart(): Cart
    {
        DB::table('fulfillment_providers')->insertOrIgnore([
            'id' => 1, 'name' => 'CJ Dropshipping', 'code' => 'cj', 'type' => 'dropshipping',
            'driver_class' => 'App\\Infrastructure\\Fulfillment\\Clients\\CJDropshippingClient',
            'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $product = Product::query()->create([
            'available_uae' => true, 'slug' => 'guest-'.Str::random(8), 'name' => 'Guest Product',
            'status' => 'active', 'currency' => 'USD', 'cost_price' => 10.0, 'selling_price' => 26.10,
            'default_fulfillment_provider_id' => 1,
            'pricing_meta' => [
                'weight_kg' => 1.0, 'cj_shipping' => 2.0, 'external_shipping' => 3.0,
                'margin_used' => 0.45, 'category_multiplier' => 1.2,
            ],
        ]);
        $variant = ProductVariant::query()->create([
            'product_id' => $product->id, 'title' => 'Default', 'sku' => 'SKU-'.Str::random(8),
            'price' => 31.50, 'currency' => 'USD', 'weight_grams' => 1000, 'metadata' => ['cj_vid' => 'VID-GUEST-1'],
        ]);
        // Only the visitor cookie identifies this cart, as after the browser session has expired.
        $cart = Cart::query()->create(['visitor_id' => self::VISITOR]);
        $cart->items()->create([
            'product_id' => $product->id, 'variant_id' => $variant->id, 'fulfillment_provider_id' => 1, 'quantity' => 1,
        ]);

        return $cart;
    }
}

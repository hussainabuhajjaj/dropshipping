<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Common\Models\Address;
use App\Http\Middleware\TrackStorefrontVisit;
use App\Http\Middleware\RequireStorefrontMarketSelection;
use App\Models\Cart;
use App\Models\Category;
use App\Models\Customer;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\Analytics\VisitTrackingService;
use App\Support\StorefrontMarket;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class AuthenticatedPaymentMarketTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware(TrackStorefrontVisit::class);
        config([
            'markets.uae_enabled' => true,
            'markets.checkout_enabled.uae' => true,
            'currency.rates.USD_AED' => 3.6725,
        ]);
    }

    public function test_uae_browsing_market_initializes_payment_page_in_aed_without_an_address(): void
    {
        [$customer, $cart] = $this->customerWithCart();

        $this->actingAs($customer, 'customer')
            ->withSession([StorefrontMarket::SESSION_KEY => 'AE'])
            ->get('/pay/cart')
            ->assertInertia(fn (Assert $page) => $page
                ->component('Payments/Index')
                ->where('initialCountry', 'AE')
                ->where('summery.currency', 'AED')
                ->where('items.0.currency', 'AED'));
    }

    public function test_ci_browsing_market_keeps_payment_page_in_xof_without_an_address(): void
    {
        [$customer] = $this->customerWithCart();

        $this->actingAs($customer, 'customer')
            ->withSession([StorefrontMarket::SESSION_KEY => 'CI'])
            ->get('/pay/cart')
            ->assertInertia(fn (Assert $page) => $page
                ->component('Payments/Index')
                ->where('initialCountry', 'CI')
                ->where('summery.currency', 'XOF')
                ->where('items.0.currency', 'XOF'));
    }

    public function test_saved_address_country_overrides_browsing_market_on_payment_page(): void
    {
        [$customer] = $this->customerWithCart();
        Address::factory()->create([
            'customer_id' => $customer->id,
            'country' => 'AE',
            'is_default' => true,
        ]);

        $this->actingAs($customer, 'customer')
            ->withSession([StorefrontMarket::SESSION_KEY => 'CI'])
            ->get('/pay/cart')
            ->assertInertia(fn (Assert $page) => $page
                ->component('Payments/Index')
                ->where('initialCountry', 'AE')
                ->where('summery.currency', 'AED')
                ->where('items.0.currency', 'AED'));
    }

    public function test_saved_ci_address_overrides_uae_browsing_market_on_payment_page(): void
    {
        [$customer] = $this->customerWithCart();
        Address::factory()->create([
            'customer_id' => $customer->id,
            'country' => 'CI',
            'is_default' => true,
        ]);

        $this->actingAs($customer, 'customer')
            ->withSession([StorefrontMarket::SESSION_KEY => 'AE'])
            ->get('/pay/cart')
            ->assertInertia(fn (Assert $page) => $page
                ->component('Payments/Index')
                ->where('initialCountry', 'CI')
                ->where('summery.currency', 'XOF')
                ->where('items.0.currency', 'XOF'));
    }

    public function test_unknown_market_does_not_label_payment_amounts_as_xof_or_aed(): void
    {
        [$customer] = $this->customerWithCart();

        $this->actingAs($customer, 'customer')
            ->withoutMiddleware(RequireStorefrontMarketSelection::class)
            ->get('/pay/cart?country=ZZ')
            ->assertInertia(fn (Assert $page) => $page
                ->component('Payments/Index')
                ->where('initialCountry', null)
                ->where('summery.currency', null)
                ->where('items.0.currency', null));
    }

    public function test_guest_uae_cart_and_market_survive_checkout_login_and_return(): void
    {
        $this->withoutMiddleware(TrackStorefrontVisit::class);

        $visitorId = 'gst_market_login_uae';
        $baseUrl = rtrim((string) config('app.url'), '/');
        [$product, $variant] = $this->purchasableProduct();
        $customer = Customer::query()->create([
            'first_name' => 'Market',
            'last_name' => 'Tester',
            'email' => 'market-login@example.com',
            'password' => Hash::make('password'),
            'address_line1' => '',
        ]);

        $this->withCookie(VisitTrackingService::WEBSITE_COOKIE, $visitorId)
            ->post($baseUrl.'/market/AE')
            ->assertOk();

        $this->withCookie(VisitTrackingService::WEBSITE_COOKIE, $visitorId)
            ->post($baseUrl.'/cart', [
                'product_id' => $product->id,
                'variant_id' => (string) $variant->id,
                'quantity' => 2,
            ])
            ->assertRedirect();

        $guestCart = Cart::query()->where('visitor_id', $visitorId)->firstOrFail();
        $this->assertDatabaseHas('cart_items', [
            'cart_id' => $guestCart->id,
            'product_id' => $product->id,
            'variant_id' => $variant->id,
            'quantity' => 2,
        ]);

        $this->withCookie(VisitTrackingService::WEBSITE_COOKIE, $visitorId)
            ->get($baseUrl.'/checkout')
            ->assertRedirect(route('pay.index', ['type' => 'cart']));
        $this->withCookie(VisitTrackingService::WEBSITE_COOKIE, $visitorId)
            ->get($baseUrl.'/pay/cart')
            ->assertOk();

        $this->withCookie(VisitTrackingService::WEBSITE_COOKIE, $visitorId)
            ->post($baseUrl.'/login', [
                'email' => $customer->email,
                'password' => 'password',
            ])
            ->assertRedirect(route('checkout.index'));

        $this->assertAuthenticatedAs($customer, 'customer');
        $this->assertSame('AE', session(StorefrontMarket::SESSION_KEY));

        $this->get($baseUrl.'/checkout')->assertRedirect(route('pay.index', ['type' => 'cart']));

        $customerCart = Cart::query()->where('user_id', $customer->id)->with('items')->firstOrFail();
        $this->assertCount(1, $customerCart->items);
        $this->assertSame(2, (int) $customerCart->items->first()->quantity);
        $this->assertDatabaseMissing('carts', ['id' => $guestCart->id]);

        $this->get($baseUrl.'/pay/cart')
            ->assertInertia(fn (Assert $page) => $page
                ->component('Payments/Index')
                ->where('market.country', 'AE')
                ->where('initialCountry', 'AE')
                ->where('summery.currency', 'AED')
                ->where('items.0.quantity', 2));
    }

    /** @return array{0: Customer, 1: Cart} */
    private function customerWithCart(): array
    {
        $customer = Customer::factory()->create();
        $cart = Cart::query()->create(['user_id' => $customer->id]);
        [$product, $variant] = $this->purchasableProduct();
        $cart->items()->create([
            'product_id' => $product->id,
            'variant_id' => $variant->id,
            'fulfillment_provider_id' => $product->default_fulfillment_provider_id,
            'quantity' => 1,
            'stock_on_hand' => $variant->stock_on_hand,
        ]);

        return [$customer, $cart];
    }

    /** @return array{0: Product, 1: ProductVariant} */
    private function purchasableProduct(): array
    {
        $category = Category::factory()->create();
        $product = Product::factory()->create([
            'available_uae' => true,
            'category_id' => $category->id,
            'is_active' => true,
            'cost_price' => 10,
            'selling_price' => 25,
            'pricing_meta' => [
                'weight_kg' => 1,
                'cj_shipping' => 2,
                'external_shipping' => 3,
                'margin_used' => 0.45,
                'category_multiplier' => 1.2,
            ],
        ]);
        $variant = ProductVariant::factory()->create([
            'product_id' => $product->id,
            'price' => 25,
            'cost_price' => 10,
            'weight_grams' => 1000,
            'stock_on_hand' => 10,
            'currency' => 'USD',
        ]);

        return [$product, $variant];
    }
}

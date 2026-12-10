<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Products\Models\Product;
use App\Domain\Products\Models\ProductVariant;
use App\Http\Middleware\RequireStorefrontMarketSelection;
use App\Models\CartItem;
use App\Models\Coupon;
use App\Models\Customer;
use App\Models\Promotion;
use App\Services\Currency\MarketMoneyService;
use App\Services\Pricing\MarketPriceContext;
use App\Services\Promotions\PromotionDisplayService;
use Illuminate\Http\Request;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class MarketStorefrontCurrencyPhaseMTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'markets.uae_enabled' => true,
            'currency.rates.USD_AED' => 3.6725,
        ]);
    }

    private function cartItem(): CartItem
    {
        $product = new Product([
            'id' => 501,
            'name' => 'Phase M Test Product',
            'slug' => 'phase-m-test-product',
            'available_uae' => true,
            'currency' => 'USD',
            'cost_price' => 10,
            'selling_price' => 26.10,
            'pricing_meta' => [
                'weight_kg' => 1,
                'cj_shipping' => 2,
                'external_shipping' => 3,
                'margin_used' => 0.45,
                'category_multiplier' => 1.2,
            ],
        ]);
        $variant = new ProductVariant([
            'id' => 502,
            'price' => 31.50,
            'cost_price' => 10,
            'currency' => 'USD',
            'weight_grams' => 1000,
        ]);
        $item = new CartItem;
        $item->setRelation('product', $product);
        $item->setRelation('variant', $variant);

        return $item;
    }

    public function test_ci_cart_item_presentation_uses_xof_and_existing_stored_price(): void
    {
        config(['currency.rates.USD_XOF' => 600]);
        app(MarketPriceContext::class)->setCountry('CI');

        $item = $this->cartItem();
        $money = app(MarketMoneyService::class);

        $this->assertSame(31.50, $item->getSinglePrice());
        $this->assertSame(18900.0, $item->getDisplayPrice());
        $this->assertSame('XOF', $money->currencyForMarket('ci'));
    }

    public function test_unknown_market_shared_cart_does_not_assign_ci_currency(): void
    {
        $this->withoutMiddleware(RequireStorefrontMarketSelection::class)
            ->get('/?country=ZZ')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('market.id', null)
                ->where('market.selection_required', true)
                ->where('cart.currency', null)
                ->where('cart.subtotal', null)
            );
    }

    public function test_uae_locale_options_hide_french_and_default_to_arabic(): void
    {
        $this->withSession(['locale' => 'fr'])
            ->get('/?country=AE')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('availableLocales.en', 'English')
                ->where('availableLocales.ar', 'العربية')
                ->missing('availableLocales.fr')
                ->where('locale', 'ar')
            );
    }

    public function test_ci_locale_options_remain_unchanged(): void
    {
        $this->get('/?country=CI')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('availableLocales.en', 'English')
                ->where('availableLocales.fr', 'Français')
            );
    }

    public function test_active_shared_storefront_context_does_not_fall_back_to_ci_copy_or_provider(): void
    {
        $layout = (string) file_get_contents(resource_path('js/Layouts/StorefrontLayout.vue'));
        $cart = (string) file_get_contents(resource_path('js/Pages/Cart/Index.vue'));
        $badges = (string) file_get_contents(resource_path('js/Components/PaymentBadges.vue'));

        $this->assertStringContainsString("option.country === marketState.value.country", $layout);
        $this->assertStringContainsString("marketState.currency", $layout);
        $this->assertStringContainsString("Choose your market to see local delivery details.", $layout);
        $this->assertStringContainsString("Choose your market to see local delivery details.", $cart);
        $this->assertStringContainsString("market === 'uae' && props.showStripe", $badges);
        $this->assertStringContainsString("market === 'ci' && props.showPaystack", $badges);
    }

    public function test_uae_campaign_threshold_label_is_presented_in_market_currency(): void
    {
        $controller = (string) file_get_contents(app_path('Http/Controllers/Storefront/CartController.php'));

        $this->assertStringContainsString("config('promotions.thresholds.high_value_min_order') ?? 50.0", $controller);
        $this->assertStringContainsString('$money->convertFromUsd($thresholdUsd, $market)', $controller);
        $this->assertStringContainsString("preg_replace('/\\$[\\d,.]+/'", $controller);
    }

    public function test_unavailable_and_stale_recent_prices_are_not_formatted_as_current_money(): void
    {
        $recent = (string) file_get_contents(resource_path('js/Components/homepage/CompactProductCard.vue'));
        $detail = (string) file_get_contents(resource_path('js/composables/useProductPromotion.js'));
        $storage = (string) file_get_contents(resource_path('js/composables/useRecentlyViewed.js'));

        $this->assertStringContainsString("props.product.currency !== page.props.market?.currency", $recent);
        $this->assertStringContainsString("product.value?.price_unavailable", $detail);
        $this->assertStringContainsString('currency: product.currency || null', $storage);
    }

    public function test_unknown_market_catalog_does_not_attach_ci_currency_to_product_prices(): void
    {
        $product = Product::query()->create([
            'available_uae' => true,
            'slug' => 'phase-m-unknown-market-'.Str::random(5),
            'name' => 'Unknown market product',
            'status' => 'active',
            'is_active' => true,
            'currency' => 'USD',
            'cost_price' => 10,
            'selling_price' => 50,
            'pricing_meta' => ['weight_kg' => 1, 'cj_shipping' => 2, 'margin_used' => 0.45],
        ]);

        $this->withoutMiddleware(RequireStorefrontMarketSelection::class)
            ->get('/products?country=ZZ')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('currency', null)
                ->where('products.data.0.price', null)
                ->where('products.data.0.currency', null)
            );

        $this->assertSame(50.0, (float) $product->fresh()->selling_price);
    }

    public function test_ae_cart_item_presentation_uses_aed_without_ci_price_or_currency(): void
    {
        config(['currency.rates.USD_AED' => 3.6725]);
        app(MarketPriceContext::class)->setCountry('AE');

        $item = $this->cartItem();
        $money = app(MarketMoneyService::class);
        $displayPrice = $item->getDisplayPrice();

        $this->assertSame(17.4, $item->getSinglePrice());
        $this->assertSame(63.9, $displayPrice);
        $this->assertSame('AED', $money->currencyForMarket('uae'));
        $this->assertNotSame('XOF', $money->currencyForMarket('uae'));
    }

    public function test_fixed_promotion_display_includes_market_currency_context(): void
    {
        config(['currency.rates.USD_AED' => 3.6725]);
        app(MarketPriceContext::class)->setCountry('AE');
        app()->instance('request', Request::create('/?country=AE', 'GET'));

        $promotion = new Promotion([
            'id' => 1,
            'name' => 'Fixed amount offer',
            'description' => 'Test offer',
            'type' => 'auto_discount',
            'value_type' => 'fixed',
            'value' => 5,
            'priority' => 1,
        ]);
        $promotion->setRelation('targets', collect());
        $promotion->setRelation('conditions', collect());

        $payload = app(PromotionDisplayService::class)->serializePromotion($promotion);

        $this->assertSame(18.36, $payload['value']);
        $this->assertSame('AED', $payload['value_currency']);
    }

    public function test_customer_cart_and_order_surfaces_do_not_convert_currency_in_the_browser(): void
    {
        foreach ([
            resource_path('js/Pages/Cart/Index.vue'),
            resource_path('js/Components/CartLineItem.vue'),
            resource_path('js/Components/homepage/StickyCartBar.vue'),
            resource_path('js/Pages/Account/Orders.vue'),
            resource_path('js/Pages/Orders/Show.vue'),
            resource_path('js/Pages/Promotions/Index.vue'),
            resource_path('js/Pages/Promotions/Deals.vue'),
            resource_path('js/Pages/Promotions/FlashSales.vue'),
            resource_path('js/Pages/Campaigns/Show.vue'),
            resource_path('js/Components/homepage/HomeFeatureBand.vue'),
            resource_path('js/Components/homepage/HomeSeasonalHero.vue'),
        ] as $file) {
            $this->assertStringNotContainsString('convertCurrency(', (string) file_get_contents($file), $file);
        }
    }

    public function test_catalog_uae_filter_and_sort_use_the_displayed_market_price(): void
    {
        config(['currency.rates.USD_AED' => 3.6725]);

        foreach ([10, 30] as $cost) {
            Product::query()->create([
                'available_uae' => true,
                'slug' => 'phase-m-catalog-'.$cost.'-'.Str::random(5),
                'name' => 'Catalog market price '.$cost,
                'status' => 'active',
                'is_active' => true,
                'currency' => 'USD',
                'cost_price' => $cost,
                'selling_price' => 500 + $cost,
                'pricing_meta' => [
                    'weight_kg' => 1,
                    'cj_shipping' => 2,
                    'external_shipping' => 3,
                    'margin_used' => 0.45,
                ],
            ]);
        }

        $this->get('/products?country=AE&min_price=60&max_price=70&sort=price_asc')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Products/Index')
                ->where('currency', 'AED')
                ->has('products.data', 1)
                ->where('products.data.0.price', 63.9)
            );
    }

    public function test_catalog_ci_price_filter_keeps_the_existing_stored_price_behavior(): void
    {
        Product::query()->create([
            'available_uae' => true,
            'slug' => 'phase-m-catalog-ci-'.Str::random(5),
            'name' => 'Catalog CI stored price',
            'status' => 'active',
            'is_active' => true,
            'currency' => 'USD',
            'cost_price' => 10,
            'selling_price' => 50,
            'pricing_meta' => ['weight_kg' => 1, 'cj_shipping' => 2, 'margin_used' => 0.45],
        ]);

        $this->get('/products?country=CI&min_price=51')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Products/Index')
                ->where('currency', 'XOF')
                ->has('products.data', 0)
            );
    }

    public function test_mobile_cart_resource_preserves_server_market_currency_and_amounts(): void
    {
        $request = Request::create('/api/mobile/v1/cart', 'GET');
        $payload = (new \App\Http\Resources\Mobile\V1\CartResource([
            'lines' => [['id' => 1, 'price' => 63.9, 'currency' => 'AED']],
            'currency' => 'AED',
            'subtotal' => 63.9,
            'total' => 63.9,
        ]))->toArray($request);

        $this->assertSame('AED', $payload['currency']);
        $this->assertSame(63.9, $payload['lines'][0]['price']);
        $this->assertSame('AED', $payload['lines'][0]['currency']);
        $this->assertSame(63.9, $payload['subtotal']);
    }

    public function test_mobile_home_currency_tracks_market_and_unknown_stays_unresolved(): void
    {
        $request = Request::create('/api/mobile/v1/home', 'GET');
        foreach (['AED', 'XOF', null] as $currency) {
            $payload = (new \App\Http\Resources\Mobile\V1\HomeResource(['currency' => $currency]))->toArray($request);
            $this->assertSame($currency, $payload['currency']);
        }
    }

    public function test_mobile_cart_market_currency_and_unknown_money_are_explicit(): void
    {
        $this->getJson('/api/mobile/v1/cart?country=AE')
            ->assertOk()->assertJsonPath('data.currency', 'AED');
        $this->getJson('/api/mobile/v1/cart?country=CI')
            ->assertOk()->assertJsonPath('data.currency', 'XOF');
        $this->getJson('/api/mobile/v1/cart?country=ZZ')
            ->assertOk()
            ->assertJsonPath('data.currency', null)
            ->assertJsonPath('data.subtotal', null)
            ->assertJsonPath('data.total', null);
    }

    public function test_wallet_coupon_keeps_usd_source_and_presents_fixed_value_in_market_currency(): void
    {
        config(['currency.rates.USD_AED' => 3.6725]);
        app()->instance('request', Request::create('/?country=AE', 'GET'));
        $coupon = new Coupon(['type' => 'fixed', 'amount' => 5, 'min_order_total' => 20]);

        $presented = app(\App\Services\Account\WalletService::class)->transformCoupon($coupon);

        $this->assertSame('USD', $presented['base_currency']);
        $this->assertSame('AED', $presented['display_currency']);
        $this->assertSame(18.36, $presented['display_amount']);
        $this->assertSame(73.45, $presented['display_min_order_total']);

        app()->instance('request', Request::create('/?country=ZZ', 'GET'));
        $unknown = app(\App\Services\Account\WalletService::class)->transformCoupon($coupon);
        $this->assertSame(5.0, (float) $unknown['amount']);
        $this->assertNull($unknown['display_currency']);
        $this->assertNull($unknown['display_amount']);
    }

    public function test_mobile_wallet_voucher_exposes_market_value_and_preserves_base_amount(): void
    {
        config(['currency.rates.USD_AED' => 3.6725]);
        app()->instance('request', Request::create('/api/mobile/v1/rewards/vouchers?country=AE', 'GET'));
        $customer = Customer::factory()->create();
        Coupon::query()->create([
            'code' => 'AEDWALLET5',
            'description' => 'Fixed wallet voucher',
            'type' => 'fixed',
            'amount' => 5,
            'min_order_total' => 20,
            'is_active' => true,
        ]);

        $voucher = app(\App\Services\Account\WalletService::class)->getVouchers($customer)[0];

        $this->assertSame(5.0, (float) $voucher['base_amount']);
        $this->assertSame('USD', $voucher['base_currency']);
        $this->assertSame(18.36, $voucher['amount']);
        $this->assertSame('AED', $voucher['currency']);
        $this->assertSame(73.45, $voucher['min_order_total']);
    }
}

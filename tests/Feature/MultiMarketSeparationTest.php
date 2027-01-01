<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Products\Models\Product;
use App\Exceptions\CartItemPriceUnavailable;
use App\Http\Middleware\ResolveStorefrontMarket;
use App\Models\CartItem;
use App\Models\HomePageSetting;
use App\Models\MarketSetting;
use App\Models\SiteSetting;
use App\Services\Markets\MarketSettingsService;
use App\Services\Pricing\MarketPriceContext;
use App\Support\StorefrontMarket;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Tests\TestCase;

class MultiMarketSeparationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'markets.uae_enabled' => true,
            'currency.rates.USD_AED' => 3.6725,
            'currency.rates.USD_XOF' => 600,
        ]);
        MarketSettingsService::flush();
    }

    private function product(string $name, bool $ci, bool $uae): Product
    {
        return Product::query()->create([
            'slug' => Str::slug($name).'-'.Str::random(5),
            'name' => $name,
            'status' => 'active',
            'is_active' => true,
            'currency' => 'USD',
            'cost_price' => 10,
            'selling_price' => 30,
            'available_ci' => $ci,
            'available_uae' => $uae,
            'pricing_meta' => ['weight_kg' => 1, 'cj_shipping' => 2, 'external_shipping' => 3, 'margin_used' => 0.45],
        ]);
    }

    /** @return array{ciOnly: Product, uaeOnly: Product, both: Product, none: Product} */
    private function catalog(): array
    {
        return [
            'ciOnly' => $this->product('CI only lamp', true, false),
            'uaeOnly' => $this->product('UAE only lamp', false, true),
            'both' => $this->product('Both markets lamp', true, true),
            'none' => $this->product('No market lamp', false, false),
        ];
    }

    /** Simulate a storefront request context (what ResolveStorefrontMarket sets up). */
    private function inStorefront(string $path, ?string $country): void
    {
        $request = Request::create($path);
        $request->attributes->set(ResolveStorefrontMarket::REQUEST_ATTRIBUTE, [
            'country' => $country,
            'market' => StorefrontMarket::marketForCountry($country),
            'currency' => null,
            'source' => 'test',
            'selection_required' => $country === null,
        ]);
        $this->app->instance('request', $request);
        app(MarketPriceContext::class)->setCountry($country);
    }

    /** @return list<string> */
    private function listedNames(string $country): array
    {
        $props = $this->get('/products?country='.$country)->assertOk()->viewData('page')['props'];

        return collect($props['products']['data'])->pluck('name')->sort()->values()->all();
    }

    public function test_new_products_default_to_ci_only(): void
    {
        $product = Product::query()->create(['slug' => 'plain-'.Str::random(5), 'name' => 'Plain', 'status' => 'active', 'currency' => 'USD']);

        $product->refresh();
        $this->assertTrue($product->available_ci);
        $this->assertFalse($product->available_uae);
        $this->assertSame(['ci'], $product->availableMarkets());
    }

    public function test_catalog_lists_only_products_enabled_for_the_active_market(): void
    {
        $this->catalog();

        $this->assertSame(['Both markets lamp', 'CI only lamp'], $this->listedNames('CI'));
        $this->assertSame(['Both markets lamp', 'UAE only lamp'], $this->listedNames('AE'));
    }

    public function test_ci_storefront_hides_products_without_any_price(): void
    {
        $this->catalog();
        $unpriced = $this->product('Unpriced lamp', true, false);
        $unpriced->forceFill(['selling_price' => 0])->save();
        $variantPriced = $this->product('Variant priced lamp', true, false);
        $variantPriced->forceFill(['selling_price' => 0])->save();
        $variantPriced->variants()->create(['title' => 'Default', 'sku' => 'VP-'.Str::random(5), 'currency' => 'USD', 'price' => 25]);

        $this->assertSame(['Both markets lamp', 'CI only lamp', 'Variant priced lamp'], $this->listedNames('CI'));
        $this->getJson('/api/mobile/v1/products/'.$unpriced->slug.'?country=CI')->assertNotFound();
        $this->getJson('/api/mobile/v1/products/'.$variantPriced->slug.'?country=CI')->assertOk();

        // Outside a storefront request (admin, queues, order history) it is still there.
        $this->app->instance('request', Request::create('/admin/products'));
        $this->assertNotNull(Product::query()->find($unpriced->id));
    }

    public function test_ci_price_sort_follows_the_displayed_cheapest_option(): void
    {
        $stale = $this->product('Stale price lamp', true, false); // product 30, options from 50
        $stale->variants()->create(['title' => 'Only', 'sku' => 'ST-'.Str::random(5), 'currency' => 'USD', 'price' => 50]);
        $this->product('Simple lamp', true, false)->forceFill(['selling_price' => 40])->save(); // shows 40

        $props = $this->get('/products?country=CI&sort=price_asc')->assertOk()->viewData('page')['props'];

        $this->assertSame(['Simple lamp', 'Stale price lamp'], collect($props['products']['data'])->pluck('name')->all());
    }

    public function test_uae_gets_its_own_legal_pages_and_ci_keeps_the_site_wide_text(): void
    {
        SiteSetting::query()->create(['refund_policy' => '<p>CI refund text</p>']);

        $uae = $this->get('/legal/refund-policy?country=AE')->assertOk()->viewData('page')['props'];
        $this->assertStringContainsString('القانون الاتحادي رقم 15 لسنة 2020', $uae['content']);

        $this->getJson('/api/mobile/v1/legal/refund?country=AE', ['X-Locale' => 'en'])
            ->assertOk()
            ->assertJsonPath('data.content', fn (string $html): bool => str_contains($html, 'Federal Law No. 15 of 2020'));

        $ci = $this->get('/legal/refund-policy?country=CI')->assertOk()->viewData('page')['props'];
        $this->assertSame('<p>CI refund text</p>', $ci['content']);

        $this->get('/legal/cookie-policy?country=AE')->assertOk();
        $this->get('/legal/user-data-deletion?country=AE')->assertOk();
    }

    public function test_direct_product_url_is_blocked_outside_its_markets(): void
    {
        ['ciOnly' => $ciOnly, 'uaeOnly' => $uaeOnly] = $this->catalog();

        $this->get('/products/'.$ciOnly->slug.'?country=AE')->assertNotFound();
        $this->get('/products/'.$uaeOnly->slug.'?country=CI')->assertNotFound();
        $this->get('/products/'.$ciOnly->slug.'?country=CI')->assertOk();
    }

    public function test_mobile_api_enforces_the_same_availability(): void
    {
        ['ciOnly' => $ciOnly, 'both' => $both] = $this->catalog();

        $this->getJson('/api/mobile/v1/products/'.$ciOnly->slug.'?country=AE')->assertNotFound();
        $this->getJson('/api/mobile/v1/products/'.$both->slug.'?country=AE')->assertOk();
    }

    public function test_cart_rejects_a_product_not_enabled_in_the_market(): void
    {
        ['ciOnly' => $ciOnly] = $this->catalog();

        $this->withSession([StorefrontMarket::SESSION_KEY => 'AE'])
            ->post('/cart', ['product_id' => $ciOnly->id, 'quantity' => 1])
            ->assertNotFound();

        $this->assertDatabaseCount('cart_items', 0);
    }

    public function test_cart_line_for_a_hidden_product_fails_closed_for_totals_and_checkout(): void
    {
        ['ciOnly' => $ciOnly] = $this->catalog();
        $item = new CartItem(['product_id' => $ciOnly->id, 'quantity' => 1]);
        $item->setRelation('product', $ciOnly);
        $item->setRelation('variant', null);

        app(MarketPriceContext::class)->setCountry('AE');
        $this->assertSame(['price' => null, 'reason' => 'product_unavailable_in_market'], $item->marketPriceResult());

        $this->expectException(CartItemPriceUnavailable::class);
        $item->getSinglePrice();
    }

    public function test_cart_line_stays_priced_in_its_own_market(): void
    {
        ['ciOnly' => $ciOnly] = $this->catalog();
        $item = new CartItem(['product_id' => $ciOnly->id, 'quantity' => 1]);
        $item->setRelation('product', $ciOnly);
        $item->setRelation('variant', null);

        app(MarketPriceContext::class)->setCountry('CI');

        $this->assertSame(30.0, $item->getSinglePrice());
    }

    public function test_admin_queue_and_history_contexts_see_every_product(): void
    {
        $this->catalog();

        // No storefront request context: admin / console / queue.
        $this->assertSame(4, Product::query()->count());

        // Order history keeps loading products whatever market is browsed.
        $this->inStorefront('/orders/SMB-1001', 'AE');
        $this->assertNull(StorefrontMarket::contextMarket());
        $this->assertSame(4, Product::query()->count());

        $this->inStorefront('/products', 'AE');
        $this->assertSame('uae', StorefrontMarket::contextMarket());
        $this->assertSame(2, Product::query()->count());
    }

    public function test_hero_content_is_independent_per_market(): void
    {
        HomePageSetting::query()->create(['market' => 'ci', 'locale' => 'en', 'hero_slides' => [['title' => 'CI back to school']]]);
        HomePageSetting::query()->create(['market' => 'uae', 'locale' => 'en', 'hero_slides' => [['title' => 'UAE summer deals']]]);

        $this->inStorefront('/', 'AE');
        $this->assertSame('UAE summer deals', HomePageSetting::latestForLocale('en')->hero_slides[0]['title']);

        $this->inStorefront('/', 'CI');
        $this->assertSame('CI back to school', HomePageSetting::latestForLocale('en')->hero_slides[0]['title']);
    }

    public function test_whatsapp_and_contact_follow_the_active_market(): void
    {
        SiteSetting::query()->create(['support_whatsapp' => '+225 07 00 00 00 01', 'support_email' => 'ci@simbazu.test']);

        $ci = $this->get('/products?country=CI')->assertOk()->viewData('page')['props'];
        $this->assertSame('+225 07 00 00 00 01', $ci['site']['support_whatsapp']);
        $this->assertSame('https://wa.me/2250700000001', $ci['marketContact']['whatsapp_url']);

        // UAE has no number yet: WhatsApp is hidden, never the CI number.
        $uae = $this->get('/products?country=AE')->assertOk()->viewData('page')['props'];
        $this->assertNull($uae['site']['support_whatsapp']);
        $this->assertNull($uae['marketContact']['whatsapp_url']);
        $this->assertNull($uae['site']['support_email']);

        MarketSetting::query()->where('market', 'uae')->firstOrFail()
            ->update(['whatsapp_number' => '+971 50 123 4567', 'support_email' => 'uae@simbazu.test']);

        $uae = $this->get('/products?country=AE')->assertOk()->viewData('page')['props'];
        $this->assertSame('https://wa.me/971501234567', $uae['marketContact']['whatsapp_url']);
        $this->assertSame('uae@simbazu.test', $uae['site']['support_email']);

        // Editing the UAE row left CI untouched.
        $ci = $this->get('/products?country=CI')->assertOk()->viewData('page')['props'];
        $this->assertSame('https://wa.me/2250700000001', $ci['marketContact']['whatsapp_url']);
        $this->assertSame('ci@simbazu.test', $ci['site']['support_email']);
        $this->assertNull(MarketSetting::query()->where('market', 'ci')->value('whatsapp_number'));
    }

    public function test_uae_defaults_to_arabic_rtl_and_switching_language_keeps_the_market(): void
    {
        $session = [StorefrontMarket::SESSION_KEY => 'AE'];

        $props = $this->withSession($session)->get('/products')->assertOk()->viewData('page')['props'];
        $this->assertSame('ar', $props['locale']);
        $this->assertSame('rtl', $props['direction']);
        $this->assertSame(['ar', 'en'], array_keys($props['availableLocales']));
        $this->assertStringContainsString('dir="rtl"', $this->withSession($session)->get('/products')->getContent());

        $this->withSession($session)->get('/locale/en')->assertRedirect();

        // The choice must last beyond the first page.
        foreach (range(1, 3) as $visit) {
            $props = $this->get('/products')->assertOk()->viewData('page')['props'];
            $this->assertSame('en', $props['locale']);
            $this->assertSame('ltr', $props['direction']);
            $this->assertSame('uae', $props['market']['id']);
        }
    }

    public function test_ci_localization_is_unchanged_and_never_arabic(): void
    {
        $this->withSession([StorefrontMarket::SESSION_KEY => 'AE', 'market_locale.uae' => 'ar']);

        $props = $this->withSession([StorefrontMarket::SESSION_KEY => 'CI', 'locale' => 'fr'])
            ->get('/products')->assertOk()->viewData('page')['props'];

        $this->assertSame('fr', $props['locale']);
        $this->assertSame('ltr', $props['direction']);
        $this->assertArrayNotHasKey('ar', $props['availableLocales']);
    }
}

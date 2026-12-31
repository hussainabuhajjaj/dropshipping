<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\WooCommerce\Services\WooCommerceProductSyncService;
use App\Domain\WooCommerce\Jobs\SyncWooProductJob;
use App\Models\MarketSetting;
use App\Models\Product;
use App\Models\ProductTranslation;
use App\Models\ProductVariant;
use App\Models\SiteSetting;
use App\Models\StorefrontCollection;
use App\Services\Currency\MarketMoneyService;
use App\Services\Markets\MarketSettingsService;
use App\Services\Notifications\NotificationBroadcastService;
use App\Services\Pricing\MarketPriceResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LoadUaeStoreTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('currency.rates.USD_AED', 3.6725);
        config()->set('services.cj.api_key', 'test-key'); // uae:load builds the CJ client; these tests never call it
    }

    public function test_approved_price_is_charged_exactly_and_an_option_price_wins(): void
    {
        $product = Product::factory()->create(['uae_price' => 31, 'selling_price' => 9]);
        $plain = ProductVariant::factory()->create(['product_id' => $product->id, 'price' => 9]);
        $dearer = ProductVariant::factory()->create(['product_id' => $product->id, 'price' => 9, 'uae_price' => 37]);

        $aed = fn (?ProductVariant $variant): float => app(MarketMoneyService::class)
            ->convertFromUsd(app(MarketPriceResolver::class)->resolve($product, $variant, 'AE')['price'], 'uae');

        $this->assertSame(31.0, $aed(null));
        $this->assertSame(31.0, $aed($plain));
        $this->assertSame(37.0, $aed($dearer));
        $this->assertSame(9.0, app(MarketPriceResolver::class)->resolve($product, $plain, 'CI')['price']);
    }

    public function test_flat_fee_replaces_courier_price_and_threshold_still_makes_delivery_free(): void
    {
        $settings = new SiteSetting(['shipping_handling_fee' => 5]);
        $this->assertSame(9.0, applyShippingRules(4.0, 20.0, 0.0, $settings));

        $settings->setAttribute('shipping_flat_fee', 2.7229);
        $settings->setAttribute('free_shipping_threshold', 40.57);
        $this->assertSame(2.7229, applyShippingRules(4.0, 20.0, 0.0, $settings));
        $this->assertSame(0.0, applyShippingRules(4.0, 40.57, 0.0, $settings));
        $this->assertSame(10.0, app(MarketMoneyService::class)->convertFromUsd(2.7229, 'uae'));
    }

    public function test_loading_fills_the_uae_and_leaves_ivory_coast_alone(): void
    {
        MarketSetting::query()->updateOrCreate(['market' => 'uae'], []);
        $product = Product::factory()->create(['name' => 'CI name', 'selling_price' => 9, 'is_active' => true]);
        $variant = ProductVariant::factory()->create(['product_id' => $product->id, 'price' => 9, 'metadata' => ['cj_vid' => 'V1']]);

        $this->mock(NotificationBroadcastService::class)->shouldNotReceive('broadcastNewProduct');
        $this->load($product, ['V1' => 37])->assertSuccessful();
        $this->load($product, ['V1' => 37])->assertSuccessful();

        $product->refresh();
        $this->assertSame(['CI name', 9.0, true, true], [$product->name, (float) $product->selling_price, $product->available_ci, $product->available_uae]);
        $this->assertSame([31.0, 37.0], [(float) $product->uae_price, (float) $variant->refresh()->uae_price]);
        $this->assertSame('ساعة', ProductTranslation::query()->where(['product_id' => $product->id, 'locale' => 'ar'])->sole()->name);
        $this->assertSame([$product->id], StorefrontCollection::query()->where('slug', 'uae-gifts')->sole()->products()->pluck('products.id')->all());
        $this->assertSame(2.7229, app(MarketSettingsService::class)->checkoutSettings('uae')->shipping_flat_fee);
        $this->assertNull(app(MarketSettingsService::class)->checkoutSettings('ci')?->shipping_flat_fee);
    }

    public function test_a_product_with_an_unknown_option_is_not_put_on_sale(): void
    {
        $product = Product::factory()->create();
        ProductVariant::factory()->create(['product_id' => $product->id, 'metadata' => ['cj_vid' => 'V1']]);

        $this->load($product, ['GONE' => 37])->assertFailed();
        $this->assertFalse($product->refresh()->available_uae);
    }

    public function test_a_uae_only_product_is_not_sent_to_woocommerce(): void
    {
        config()->set('woocommerce.enabled', true);
        $sync = $this->mock(WooCommerceProductSyncService::class);
        $uaeOnly = Product::withoutEvents(fn () => Product::factory()->create(['slug' => 'uae-only', 'code' => 'PRD-UAEONLY1', 'available_ci' => false]));
        $sync->shouldNotReceive('syncProduct');

        (new SyncWooProductJob($uaeOnly->id))->handle($sync);
    }

    private function load(Product $product, array $options): \Illuminate\Testing\PendingCommand
    {
        $file = tempnam(sys_get_temp_dir(), 'uae');
        file_put_contents($file, json_encode([
            'settings' => ['shipping_flat_fee' => 2.7229],
            'products' => [['id' => $product->id, 'price' => 31, 'options' => $options, 'name_ar' => 'ساعة', 'description_ar' => 'وصف']],
            'collections' => [['slug' => 'uae-gifts', 'fields' => ['title' => 'Gifts'], 'products' => [['id' => $product->id]]]],
        ]));

        return $this->artisan('uae:load', ['file' => $file]);
    }
}

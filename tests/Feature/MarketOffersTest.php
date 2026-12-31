<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Http\Middleware\ResolveStorefrontMarket;
use App\Models\Category;
use App\Models\Coupon;
use App\Models\Customer;
use App\Models\Product;
use App\Services\CampaignManager;
use App\Services\Coupons\CouponValidator;
use App\Support\StorefrontMarket;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Tests\TestCase;

class MarketOffersTest extends TestCase
{
    use RefreshDatabase;

    private function shopFrom(string $country, string $path = '/cart'): void
    {
        $this->app->forgetScopedInstances();
        $this->app->instance('request', $request = Request::create($path));
        $request->attributes->set(ResolveStorefrontMarket::REQUEST_ATTRIBUTE, [
            'country' => $country, 'market' => StorefrontMarket::marketForCountry($country),
        ]);
    }

    public function test_a_code_only_works_in_its_own_market(): void
    {
        $base = ['type' => 'percent', 'amount' => 40, 'is_active' => true, 'applicable_to' => 'all'];
        Coupon::create($base + ['code' => 'OLDCI']);
        Coupon::create($base + ['code' => 'ONLYUAE', 'market' => 'uae']);
        Coupon::create($base + ['code' => 'BOTH', 'market' => 'all']);
        $works = fn (string $code): bool => app(CouponValidator::class)->resolveFromSession(['code' => $code]) !== null;

        $this->shopFrom('AE');
        $this->assertSame([false, true, true], array_map($works, ['OLDCI', 'ONLYUAE', 'BOTH']));

        // Paying is the step that charges the money, so it must follow the same rule.
        $this->shopFrom('AE', '/paystack/initialize');
        $this->assertSame([false, true, true], array_map($works, ['OLDCI', 'ONLYUAE', 'BOTH']));
        $this->shopFrom('AE', '/paystack/callback');
        $this->assertNull(StorefrontMarket::contextMarket());

        $this->shopFrom('CI');
        $this->assertSame([true, false, true], array_map($works, ['OLDCI', 'ONLYUAE', 'BOTH']));
    }

    public function test_built_in_discounts_do_not_run_in_the_uae(): void
    {
        $customer = Customer::factory()->create();

        $this->shopFrom('AE');
        $this->assertSame(0.0, app(CampaignManager::class)->bestForCart([], 200.0, $customer)['amount']);

        $this->shopFrom('CI');
        $this->assertGreaterThan(0, app(CampaignManager::class)->bestForCart([], 200.0, $customer)['amount']);
    }

    public function test_app_accepts_uae_and_ivory_coast_mobile_numbers_only(): void
    {
        $rule = ['phone' => (new \App\Http\Requests\Api\Mobile\V1\Auth\RegisterRequest())->rules()['phone']];
        $valid = fn (string $phone): bool => Validator::make(['phone' => $phone], $rule)->passes();

        foreach (['+971501234567', '971501234567', '0501234567', '+2250102030405'] as $phone) {
            $this->assertTrue($valid($phone), $phone);
        }
        foreach (['+97141234567', '+34600000000', '12345'] as $phone) {
            $this->assertFalse($valid($phone), $phone);
        }
    }

    public function test_app_home_counts_products_three_levels_down(): void
    {
        $top = Category::factory()->create(['parent_id' => null, 'is_active' => true]);
        $middle = Category::factory()->create(['parent_id' => $top->id, 'is_active' => true]);
        $leaf = Category::factory()->create(['parent_id' => $middle->id, 'is_active' => true]);
        $product = Product::factory()->create(['category_id' => $leaf->id, 'is_active' => true]);

        $method = new \ReflectionMethod(\App\Http\Controllers\Api\Mobile\V1\HomeController::class, 'categoryTreeProducts');
        [$counts, $latest] = $method->invoke(app(\App\Http\Controllers\Api\Mobile\V1\HomeController::class));

        $this->assertSame([1, 1, 1], [$counts[$top->id], $counts[$middle->id], $counts[$leaf->id]]);
        $this->assertSame($product->id, $latest[$top->id]);
    }

    public function test_uae_menu_hides_featured_categories_without_uae_products(): void
    {
        $empty = Category::factory()->create(['parent_id' => null, 'is_active' => true, 'is_featured' => true]);
        $sold = Category::factory()->create(['parent_id' => null, 'is_active' => true, 'is_featured' => true]);
        $child = Category::factory()->create(['parent_id' => $sold->id, 'is_active' => true]);
        Product::factory()->create(['category_id' => $empty->id, 'is_active' => true]);
        Product::factory()->create(['category_id' => $child->id, 'is_active' => true, 'available_uae' => true]);
        $menu = new class {
            use \App\Http\Controllers\Storefront\Concerns\FormatsCategories;

            public function ids(): array
            {
                return array_column($this->rootCategoriesTree(['children', 'children.children']), 'id');
            }
        };

        $this->shopFrom('AE');
        $this->assertSame([$sold->id], $menu->ids());
        $this->assertSame([$sold->id], Category::query()->featured()->stocked()->pluck('id')->all());

        $this->shopFrom('CI');
        $this->assertEqualsCanonicalizing([$empty->id, $sold->id], $menu->ids());
    }
}

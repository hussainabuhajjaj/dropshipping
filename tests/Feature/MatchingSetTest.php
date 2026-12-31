<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Cart;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Promotion;
use App\Services\Analytics\VisitTrackingService;
use App\Services\Notifications\NotificationBroadcastService;
use App\Services\ProductRecommendationService;
use App\Services\Promotions\PromotionDisplayService;
use App\Services\Promotions\PromotionEngine;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Tests\TestCase;

class MatchingSetTest extends TestCase
{
    use RefreshDatabase;

    public function test_discount_applies_only_to_complete_sets(): void
    {
        [$variants] = $this->createSet();
        [$a, $b, $c] = $variants->pluck('product_id')->all();
        $line = fn (int $id, float $price, int $quantity = 1) => ['product_id' => $id, 'price' => $price, 'quantity' => $quantity];

        $this->assertSame(0, $this->discount([$line($a, 20), $line($b, 20)]));
        $this->assertSame(3.0, $this->discount([$line($a, 20), $line($b, 20), $line($c, 20)]));
        // The spare A and the unrelated product stay at full price.
        $this->assertSame(3.0, $this->discount([$line($a, 20, 2), $line($b, 20), $line($c, 20), $line(999999, 50)]));
        $this->assertSame(6.0, $this->discount([$line($a, 20, 2), $line($b, 20, 2), $line($c, 20, 2)]));
    }

    public function test_set_is_hidden_when_an_item_is_not_on_sale_and_never_badges_single_products(): void
    {
        [$variants] = $this->createSet();
        $product = Product::query()->findOrFail($variants[0]->product_id);
        $service = app(ProductRecommendationService::class);

        $this->assertCount(3, $service->matchingSet($product)['products']);
        $this->assertSame([], app(PromotionDisplayService::class)->getForPlacement('product', [$product->id]));

        Product::query()->whereKey($variants[2]->product_id)->update(['is_active' => false]);
        $this->assertNull($service->matchingSet($product));
    }

    public function test_switching_a_set_on_sends_no_customer_notification(): void
    {
        $this->mock(NotificationBroadcastService::class)->shouldNotReceive('broadcastPromotion');

        [, $promotion] = $this->createSet();
        $promotion->update(['is_active' => false]);
        $promotion->update(['is_active' => true]);
    }

    public function test_adding_a_set_is_all_or_nothing(): void
    {
        [$variants] = $this->createSet();
        $payload = ['items' => $variants->map(fn ($variant) => ['product_id' => $variant->product_id, 'variant_id' => $variant->id])->all()];

        $variants[2]->update(['stock_on_hand' => 0]);
        $this->withCookie(VisitTrackingService::WEBSITE_COOKIE, 'gst_set_test')->post('/cart/set', $payload)->assertSessionHasErrors('cart');
        $this->assertDatabaseCount('cart_items', 0);

        $variants[2]->update(['stock_on_hand' => 5]);
        $this->withCookie(VisitTrackingService::WEBSITE_COOKIE, 'gst_set_test')->post('/cart/set', $payload)->assertSessionHasNoErrors();
        $this->assertSame(3, Cart::query()->where('visitor_id', 'gst_set_test')->firstOrFail()->items()->count());
    }

    private function discount(array $lines): float|int
    {
        return app(PromotionEngine::class)->applyPromotions([
            'lines' => $lines,
            'subtotal' => collect($lines)->sum(fn ($line) => $line['price'] * $line['quantity']),
        ])['total_discount'];
    }

    /** @return array{Collection<int, ProductVariant>, Promotion} */
    private function createSet(): array
    {
        $variants = Collection::times(3, fn () => ProductVariant::factory()->create([
            'product_id' => Product::factory()->create(['is_active' => true, 'default_fulfillment_provider_id' => null])->id,
            'price' => 20,
            'stock_on_hand' => 5,
        ]));

        $promotion = Promotion::query()->create([
            'market' => 'all', 'name' => 'Blue gift set', 'type' => Promotion::TYPE_BUNDLE,
            'value_type' => 'percentage', 'value' => 5, 'is_active' => true,
        ]);
        $promotion->targets()->createMany($variants->map(fn ($variant) => [
            'target_type' => 'product', 'target_id' => $variant->product_id, 'product_variant_id' => $variant->id,
        ])->all());

        return [$variants, $promotion];
    }
}

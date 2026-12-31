<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Common\Models\Address;
use App\Domain\Fulfillment\DTOs\FulfillmentRequestData;
use App\Domain\Fulfillment\Exceptions\FulfillmentException;
use App\Domain\Fulfillment\Models\FulfillmentProvider;
use App\Domain\Fulfillment\Strategies\CJDropshippingFulfillmentStrategy;
use App\Domain\Orders\Models\Order;
use App\Domain\Orders\Models\OrderItem;
use App\Domain\Orders\Services\OrderCostBreakdownService;
use App\Infrastructure\Fulfillment\Clients\CJDropshippingClient;
use App\Models\LocalWareHouse;
use App\Models\ProductVariant;
use App\Models\OrderShipping;
use App\Services\Api\ApiResponse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CjUaeDirectDispatchTest extends TestCase
{
    use RefreshDatabase;

    public function test_uae_order_ships_to_the_customer_with_the_paid_service(): void
    {
        $payload = $this->dispatchFor('AE');

        $this->assertSame('AE', $payload['shippingCountryCode']);
        $this->assertSame('Test Customer', $payload['shippingCustomerName']);
        $this->assertSame('Test Street 1', $payload['shippingAddress']);
        $this->assertSame('Dubai', $payload['shippingCity']);
        $this->assertSame('CJPacket Test Line', $payload['logisticName']);
    }

    public function test_ci_order_still_ships_to_the_warehouse(): void
    {
        $payload = $this->dispatchFor('CI');

        $this->assertSame('CN', $payload['shippingCountryCode']);
        $this->assertSame('Warehouse Street 9', $payload['shippingAddress']);
    }

    public function test_uae_order_without_a_uae_address_is_never_sent(): void
    {
        $this->expectException(FulfillmentException::class);

        $this->dispatchFor('CI', ['market' => 'uae'], expectCall: false);
    }

    public function test_uae_order_without_a_saved_service_is_never_sent(): void
    {
        $this->expectException(FulfillmentException::class);

        $this->dispatchFor('AE', service: null, expectCall: false);
    }

    public function test_warehouse_shipping_is_only_a_cost_on_ci_orders(): void
    {
        foreach (['AE' => 0.0, 'CI' => 6.0] as $country => $expected) {
            $order = $this->order($country);
            $order = app(OrderCostBreakdownService::class)->recalculate($order);

            $this->assertEquals($expected, (float) $order->supplier_external_shipping_total, $country);
        }
    }

    private function order(string $country, array $attributes = []): Order
    {
        $address = Address::factory()->create([
            'name' => 'Test Customer', 'phone' => '+971500000000', 'line1' => 'Test Street 1',
            'city' => 'Dubai', 'state' => 'Dubai', 'postal_code' => null, 'country' => $country,
        ]);
        $order = Order::factory()->create($attributes + ['currency' => 'USD', 'shipping_address_id' => $address->id]);
        $variant = ProductVariant::factory()->create([
            'cj_vid' => 'VID-'.$order->id, 'currency' => 'USD',
            'metadata' => ['pricing_meta' => ['external_shipping' => 6]],
        ]);
        OrderItem::factory()->create(['order_id' => $order->id, 'product_variant_id' => $variant->id, 'quantity' => 1, 'unit_price' => 10, 'total' => 10]);

        return $order->fresh();
    }

    private function dispatchFor(string $country, array $attributes = [], ?string $service = 'CJPacket Test Line', bool $expectCall = true): ?array
    {
        LocalWareHouse::query()->create([
            'name' => 'Warehouse', 'phone' => '123', 'line1' => 'Warehouse Street 9', 'city' => 'Guangzhou',
            'state' => 'Guangdong', 'postal_code' => '510000', 'country' => 'CN', 'is_default' => true,
        ]);
        $provider = FulfillmentProvider::query()->create([
            'name' => 'CJ Dropshipping', 'code' => 'cj', 'type' => 'supplier',
            'driver_class' => CJDropshippingFulfillmentStrategy::class, 'is_active' => true,
        ]);
        $order = $this->order($country, $attributes);
        if ($service) {
            OrderShipping::query()->create([
                'order_id' => $order->id, 'fulfillment_provider_id' => $provider->id,
                'name' => $service, 'price' => 5, 'total_postage_fee' => 5,
            ]);
        }

        $sent = null;
        $client = $this->createMock(CJDropshippingClient::class);
        $client->expects($expectCall ? $this->once() : $this->never())
            ->method('createOrderV2')
            ->willReturnCallback(function (array $payload) use (&$sent) {
                $sent = $payload;

                return ApiResponse::success(['orderId' => 'CJ-TEST-1']);
            });

        (new CJDropshippingFulfillmentStrategy($client))->dispatch(new FulfillmentRequestData(
            order_id: $order->id,
            order_items: $order->orderItems()->get()->toArray(),
            orderItem: null,
            provider: $provider,
        ));

        return $sent;
    }
}

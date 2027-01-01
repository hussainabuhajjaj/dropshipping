<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Fulfillment\Models\FulfillmentJob;
use App\Domain\Fulfillment\Strategies\CJDropshippingFulfillmentStrategy;
use App\Domain\Orders\Models\Order;
use App\Domain\Orders\Models\Shipment;
use App\Http\Controllers\Webhooks\CJWebhookController;
use App\Models\CJWebhookLog;
use App\Models\Setting;
use App\Models\User;
use App\Notifications\AdminOrderEventNotification;
use App\Notifications\OrderStatusChanged;
use App\Notifications\Orders\InTransitNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class CJWebhookControllerTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Setting::setSetting(['cj_open_id' => '123']);
    }

    public function test_it_accepts_the_signed_example_from_cj_documentation(): void
    {
        $body = '{"messageId":"123111","messageType":"INSERT","params":"123","type":"PRODUCT"}';

        $this->deliver($body, 'AHxoGFMoS/4mZfJ5vFes5//Pz2QibFQhh3GlrTtnWpk=')->assertOk();
        $this->assertDatabaseHas('cj_webhook_logs', ['message_id' => '123111', 'processed' => true]);

        // CJ may send the same message twice.
        $this->deliver($body, 'AHxoGFMoS/4mZfJ5vFes5//Pz2QibFQhh3GlrTtnWpk=')->assertOk();
        $this->assertSame(1, CJWebhookLog::query()->where('message_id', '123111')->count());
    }

    public function test_it_refuses_a_wrong_signature_a_wrong_address_key_and_a_missing_account_number(): void
    {
        $body = '{"messageId":"m1"}';
        $sign = base64_encode(hash_hmac('sha256', $body, '123', true));

        $this->deliver($body, 'wrong')->assertUnauthorized();
        $this->deliver($body, null)->assertUnauthorized();
        $this->deliver($body, $sign, '/webhooks/cj')->assertUnauthorized();
        $this->deliver($body, $sign, '/webhooks/cj/order-status')->assertUnauthorized();

        Setting::query()->where('key', 'cj_open_id')->delete();
        $this->deliver($body, base64_encode(hash_hmac('sha256', $body, '', true)))->assertUnauthorized();
        $this->assertSame(0, CJWebhookLog::query()->count());
    }

    public function test_delivery_messages_update_the_order_and_email_each_step_once(): void
    {
        Notification::fake();
        $order = $this->cjOrder();

        // A tracking number exists before the parcel leaves: nothing to tell the customer yet.
        $this->message('ORDER', ['cjOrderId' => 'CJ1', 'orderStatus' => 'UNSHIPPED', 'trackNumber' => 'T1']);
        $this->assertNull($order->refresh()->customer_status);
        Notification::assertNothingSent();

        $this->tracking(1);
        $this->assertSame('dispatched', $order->refresh()->customer_status);
        $this->tracking(5);
        $this->tracking(6);
        $this->tracking(2);
        $this->assertSame('in_transit', $order->refresh()->customer_status);
        Notification::assertSentOnDemandTimes(OrderStatusChanged::class, 1);
        Notification::assertSentOnDemandTimes(InTransitNotification::class, 1);

        $this->tracking(12);
        $this->assertSame('delivered', $order->refresh()->customer_status);
        $this->assertSame('fulfilled', $order->status);

        // The row made when the order was placed was filled in, not doubled.
        $shipment = Shipment::query()->where('order_id', $order->id)->sole();
        $this->assertSame('T1', $shipment->tracking_number);
        $this->assertSame('Left the warehouse', $shipment->raw_events[0]['activity']);
        $this->assertNotNull($shipment->delivered_at);
        $this->assertSame(0, CJWebhookLog::query()->where('processed', false)->count());

        $this->withSession(['storefront_market_country' => 'AE'])
            ->get('/orders/track?'.http_build_query(['number' => $order->number, 'email' => $order->email, 'country' => 'AE']))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('tracking.status', 'Delivered')
                ->where('tracking.shipments.0.tracking_number', 'T1'));
    }

    public function test_an_order_is_delivered_only_when_its_last_parcel_is(): void
    {
        Notification::fake();
        $order = $this->cjOrder();

        $this->tracking(5);
        $this->tracking(5, 'T2');
        $this->tracking(12);
        $this->assertSame('in_transit', $order->refresh()->customer_status);

        $this->tracking(12, 'T2');
        $this->assertSame('delivered', $order->refresh()->customer_status);
    }

    public function test_problems_alert_the_staff_once_and_not_the_customer(): void
    {
        Notification::fake();
        $admin = User::factory()->create(['role' => 'admin']);
        $order = $this->cjOrder();

        $this->tracking(13);
        $this->tracking(13);
        Notification::assertSentToTimes($admin, AdminOrderEventNotification::class, 1);
        $this->assertNull($order->refresh()->customer_status);

        $this->message('ORDER', ['cjOrderId' => 'CJ1', 'orderStatus' => 'CANCELLED']);
        $this->assertSame('failed', FulfillmentJob::query()->sole()->status);
        Notification::assertSentToTimes($admin, AdminOrderEventNotification::class, 2);

        $order->update(['status' => 'cancelled']);
        $this->tracking(5);
        $this->assertNull($order->refresh()->customer_status);
    }

    public function test_the_command_asks_cj_for_order_and_delivery_messages_only(): void
    {
        config(['services.cj.api_key' => 'test-key', 'services.cj.base_url' => 'https://cj.test']);
        Setting::setSetting(['cj_access_token' => 'token', 'cj_access_expiry' => time() + 86400]);
        Http::fake(['cj.test/v1/webhook/set' => Http::response(['code' => 200, 'result' => true, 'message' => 'Success', 'data' => true])]);

        $this->artisan('cj:webhooks-enable')->assertSuccessful();

        $topic = ['type' => 'ENABLE', 'callbackUrls' => [CJWebhookController::callbackUrl()]];
        Http::assertSent(fn ($request): bool => $request->data() === ['order' => $topic, 'logistics' => $topic]);
    }

    private function cjOrder(): Order
    {
        DB::table('fulfillment_providers')->insertOrIgnore([
            'id' => 1, 'name' => 'CJ', 'code' => 'cj', 'type' => 'dropshipping',
            'driver_class' => CJDropshippingFulfillmentStrategy::class,
            'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('fulfillment_providers')->where('id', 1)->update(['driver_class' => CJDropshippingFulfillmentStrategy::class]);

        $order = Order::factory()->create([
            'customer_id' => null, 'email' => 'guest@example.com', 'is_guest' => true, 'guest_name' => 'Noor Ali',
            'market' => 'uae', 'currency' => 'AED', 'status' => 'fulfilling', 'cj_order_id' => 'CJ1',
        ]);
        $item = $order->orderItems()->first() ?? \App\Domain\Orders\Models\OrderItem::factory()->create(['order_id' => $order->id]);
        FulfillmentJob::query()->create([
            'order_id' => $order->id, 'fulfillment_provider_id' => 1, 'status' => 'succeeded',
            'external_reference' => 'CJ1', 'payload' => ['order_item_ids' => [$item->id]],
        ]);
        Shipment::query()->create(['order_id' => $order->id, 'cj_order_id' => 'CJ1']);

        return $order;
    }

    private function tracking(int $status, string $number = 'T1'): void
    {
        $this->message('LOGISTIC', [
            'orderId' => 'CJ1', 'trackingNumber' => $number, 'trackingStatus' => $status, 'logisticName' => 'CJPacket',
            'logisticsTrackEvents' => json_encode([['status' => $status, 'activity' => 'Left the warehouse']]),
        ]);
    }

    private function message(string $type, array $params): void
    {
        $body = json_encode(['messageId' => uniqid('m', true), 'type' => $type, 'messageType' => 'UPDATE', 'params' => $params]);
        $this->deliver($body, base64_encode(hash_hmac('sha256', $body, '123', true)))->assertOk();
    }

    private function deliver(string $body, ?string $sign, ?string $url = null): TestResponse
    {
        $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];

        return $this->call('POST', $url ?? CJWebhookController::callbackUrl(), [], [], [], $server + ($sign === null ? [] : ['HTTP_SIGN' => $sign]), $body);
    }
}

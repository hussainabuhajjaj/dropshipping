<?php

declare(strict_types=1);

namespace App\Http\Controllers\Webhooks;

use App\Domain\Fulfillment\Models\FulfillmentJob;
use App\Domain\Fulfillment\Strategies\CJDropshippingFulfillmentStrategy;
use App\Domain\Orders\Models\Order;
use App\Domain\Orders\Models\Shipment;
use App\Domain\Products\Services\CjProductImportService;
use App\Http\Controllers\Controller;
use App\Models\CJWebhookLog;
use App\Models\Setting;
use App\Models\User;
use App\Notifications\AdminOrderEventNotification;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

class CJWebhookController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $this->verifySignature($request);

        $payload = $this->readPayload($request);

        $messageId = $payload['messageId'] ?? null;
        $requestId = $payload['requestId'] ?? null;

        // Idempotency: if we already saw this messageId, skip processing to avoid double-work.
        if ($messageId !== null) {
            $existing = CJWebhookLog::query()->where('message_id', $messageId)->first();
            if ($existing) {
                // Update attempts and keep a short trace but don't re-process
                $existing->increment('attempts');
                Log::info('Duplicate CJ webhook received; skipping processing', [
                    'message_id' => $messageId,
                    'existing_id' => $existing->id,
                ]);

                return response()->json(['ok' => true]);
            }
        }

        $log = CJWebhookLog::create([
            'message_id' => $messageId,
            'request_id' => $requestId,
            'type' => $payload['type'] ?? null,
            'message_type' => $payload['messageType'] ?? null,
            'payload' => $payload,
            'attempts' => 0,
            'processed' => false,
        ]);

        Log::info('CJ webhook received', [
            'id' => $log->id,
            'message_id' => $log->message_id,
            'request_id' => $log->request_id,
            'type' => $log->type,
            'message_type' => $log->message_type,
        ]);

        // Process, and record processing result for observability and retries
        try {
            $this->handleOrderStatus($payload);
            $this->handleProductSync($payload);

            $log->update([
                'processed' => true,
                'processed_at' => now(),
                'attempts' => $log->attempts + 1,
                'last_error' => null,
            ]);
        } catch (\Throwable $e) {
            $log->update([
                'attempts' => $log->attempts + 1,
                'last_error' => substr($e->getMessage(), 0, 2000),
            ]);

            Log::warning('CJ webhook processing failed', [
                'id' => $log->id,
                'error' => $e->getMessage(),
            ]);
        }

        // Keep response under 3 seconds — defer heavy work to queues if needed.
        return response()->json(['ok' => true]);
    }

    private function handleOrderStatus(array $payload): void
    {
        $externalId = $this->extractValue($payload, [
            'params.cjOrderId',
            'params.orderId',
            'orderId',
            'data.orderId',
        ]);
        $orderNumber = $this->extractValue($payload, [
            'params.orderNumber',
            'params.storeOrderNumbers.0',
            'orderNumber',
            'data.orderNumber',
        ]);

        if (! $externalId && ! $orderNumber) {
            return;
        }

        $job = $this->resolveFulfillmentJob($externalId, $orderNumber);
        $order = $job ? Order::find($job->order_id) : null;
        if (! $order || $job->provider?->driver_class !== CJDropshippingFulfillmentStrategy::class) {
            return;
        }

        $orderStatus = Str::upper((string) $this->extractValue($payload, ['params.orderStatus', 'status', 'data.status']));
        $trackingStatus = (int) $this->extractValue($payload, ['params.trackingStatus']);

        // A tracking number alone does not mean the parcel has left: only these do.
        $customerStatus = match (true) {
            $trackingStatus === 12, $orderStatus === 'DELIVERED' => 'delivered',
            $trackingStatus === 10 => 'out_for_delivery',
            in_array($trackingStatus, [5, 6, 7, 8, 9, 11], true) => 'in_transit',
            in_array($trackingStatus, [1, 2, 4], true), $orderStatus === 'SHIPPED' => 'dispatched',
            default => null,
        };
        $problem = match (true) {
            $orderStatus === 'CANCELLED' => 'CJ cancelled this order',
            $trackingStatus === 3 => 'The parcel is being returned to the warehouse',
            $trackingStatus === 13 => 'Delivery failed',
            $trackingStatus === 14 => 'The parcel is being returned',
            default => null,
        };

        if ($orderStatus === 'CANCELLED') {
            $job->update(['status' => 'failed', 'last_error' => $problem]);
        }

        $trackingNumber = $this->extractValue($payload, [
            'params.trackNumber',
            'params.trackingNumber',
            'trackingNumber',
            'data.trackingNumber',
        ]);
        if ($trackingNumber) {
            $this->recordShipment($payload, $job, $order, $externalId, $trackingNumber, $customerStatus);
        }

        if ($problem) {
            $this->alertStaff($order, $problem, $trackingNumber);
        }

        if (! $customerStatus || in_array($order->status, ['cancelled', 'refunded'], true)) {
            return;
        }

        if ($customerStatus === 'delivered') {
            // CJ can split an order into several parcels: wait for the last one.
            $parcelsLeft = Shipment::query()->where('order_id', $order->id)
                ->whereNotNull('tracking_number')->whereNull('delivered_at')->exists();
            if ($parcelsLeft) {
                return;
            }
            $order->update(['status' => 'fulfilled']);
        }

        $order->updateCustomerStatus($customerStatus);
    }

    private function recordShipment(array $payload, FulfillmentJob $job, Order $order, ?string $externalId, string $trackingNumber, ?string $customerStatus): void
    {
        $orderItemIds = $job->orderItemIds();
        $cjOrderId = $externalId ?: $order->cj_order_id;
        $shipments = fn () => Shipment::query()->where('order_id', $order->id);

        // The row made when the order was placed has no tracking number yet: fill that one in.
        $shipment = $shipments()->where('tracking_number', $trackingNumber)->first()
            ?? $shipments()->whereNull('tracking_number')->where('cj_order_id', $cjOrderId)->first()
            ?? new Shipment(['order_id' => $order->id]);

        $events = Arr::get($payload, 'params.logisticsTrackEvents') ?? Arr::get($payload, 'events');

        $shipment->fill(array_filter([
            // The tracking page finds parcels through an order item.
            'order_item_id' => $shipment->order_item_id ?? $orderItemIds[0] ?? null,
            'cj_order_id' => $cjOrderId,
            'tracking_number' => $trackingNumber,
            'tracking_url' => $this->extractValue($payload, ['params.trackingUrl', 'trackingUrl', 'data.trackingUrl']),
            'carrier' => $this->extractValue($payload, ['params.trackingProvider', 'params.carrier', 'params.logisticName', 'carrier']),
            'logistic_name' => $this->extractValue($payload, ['params.logisticName', 'logisticName']),
            'raw_events' => is_string($events) ? json_decode($events, true) : $events,
        ]));
        if ($customerStatus) {
            $shipment->shipped_at ??= now();
        }
        if ($customerStatus === 'delivered') {
            $shipment->delivered_at ??= now();
        }
        $shipment->save();

        foreach ($orderItemIds as $orderItemId) {
            $shipment->items()->firstOrCreate(['order_item_id' => $orderItemId]);
        }
    }

    private function alertStaff(Order $order, string $problem, ?string $trackingNumber): void
    {
        // CJ repeats its messages: one alert per order and problem.
        if (Cache::add('cj-delivery-problem:'.$order->id.':'.$problem, true, now()->addMonth())) {
            Notification::send(
                User::query()->whereIn('role', ['admin', 'staff'])->get(),
                new AdminOrderEventNotification($order, $problem, $trackingNumber ? "Tracking #: {$trackingNumber}" : null)
            );
        }
    }

    private function handleProductSync(array $payload): void
    {
        $orderId = $this->extractValue($payload, [
            'params.cjOrderId',
            'params.orderId',
            'orderId',
            'data.orderId',
        ]);
        if ($orderId) {
            return;
        }

        $pid = $this->extractValue($payload, ['params.pid', 'params.productId', 'pid', 'productId', 'product_id', 'data.pid', 'data.productId']);
        $productSku = $this->extractValue($payload, ['params.productSku', 'params.productSKU', 'productSku', 'productSKU', 'data.productSku', 'data.productSKU']);
        $variantSku = $this->extractValue($payload, ['params.variantSku', 'params.variantSKU', 'variantSku', 'variantSKU', 'params.sku', 'sku', 'data.variantSku', 'data.variantSKU', 'data.sku']);

        if (! $pid && ! $productSku && ! $variantSku) {
            return;
        }

        $importer = app(CjProductImportService::class);

        $lookupType = $pid ? 'pid' : ($productSku ? 'productSku' : 'variantSku');
        $lookupValue = $pid ?: ($productSku ?: $variantSku);

        if (! $lookupValue) {
            return;
        }

        try {
            $importer->importByLookup($lookupType, $lookupValue, [
                'respectSyncFlag' => true,
                'respectLocks' => true,
                'syncImages' => true,
                'syncVariants' => true,
            ]);
        } catch (\Throwable $e) {
            Log::warning('CJ webhook product sync failed', [
                'lookup_type' => $lookupType,
                'lookup_value' => $lookupValue,
                'error' => $e->getMessage(),
            ]);
        }
    }

    private function extractValue(array $payload, array $keys): ?string
    {
        foreach ($keys as $key) {
            $value = Arr::get($payload, $key);
            if (is_scalar($value)) {
                $normalized = trim((string) $value);
                if ($normalized !== '') {
                    return $normalized;
                }
            }
        }

        return null;
    }

    private function resolveFulfillmentJob(?string $externalId, ?string $orderNumber): ?FulfillmentJob
    {
        if ($externalId) {
            $job = FulfillmentJob::with('provider')
                ->where('external_reference', $externalId)
                ->first();

            if ($job) {
                return $job;
            }
        }

        $query = FulfillmentJob::with('provider');

        if ($externalId || $orderNumber) {
            $query->whereHas('order', function ($orderQuery) use ($externalId, $orderNumber): void {
                if ($externalId) {
                    $orderQuery->where('cj_order_id', $externalId)
                        ->orWhere('cj_shipment_order_id', $externalId);
                }

                if ($orderNumber) {
                    $orderQuery->orWhere('number', $orderNumber);
                }
            });
        }

        return $query->first();
    }

    private function readPayload(Request $request): array
    {
        $payload = $request->json()->all();

        if ($payload === []) {
            $payload = $request->all();
        }

        return is_array($payload) ? $payload : [];
    }

    /** The address CJ is given: its private key is a second check, because CJ signs with nothing but our account number. */
    public static function callbackUrl(): string
    {
        return route('webhooks.cj', ['key' => self::urlKey()]);
    }

    private static function urlKey(): string
    {
        return hash_hmac('sha256', 'cj-webhook', (string) config('app.key'));
    }

    /** CJ signs the exact body it sends: base64 of HMAC-SHA256 with our CJ openId as the secret. */
    private function verifySignature(Request $request): void
    {
        $openId = (string) (new Setting())->valueOf('cj_open_id', '');
        $expected = base64_encode(hash_hmac('sha256', $request->getContent(), $openId, true));

        if ($openId === ''
            || ! hash_equals(self::urlKey(), (string) $request->query('key'))
            || ! hash_equals($expected, (string) $request->header('sign'))) {
            Log::warning('CJ webhook refused: wrong key or signature');
            abort(401, 'Invalid CJ signature');
        }
    }
}

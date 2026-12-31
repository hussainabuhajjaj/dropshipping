<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Domain\Common\Models\Address;
use App\Domain\Orders\Models\Order;
use App\Domain\Payments\Models\Payment;
use App\Infrastructure\Payments\Stripe\StripeRefundService;
use App\Services\Markets\MarketSettingsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

class StripeRefundServiceTest extends TestCase
{
    use RefreshDatabase;

    private function paidPayment(): Payment
    {
        config()->set('services.stripe.secret', 'sk_test_refund');
        $address = Address::create(['name' => 'Test', 'phone' => '0500000000', 'line1' => 'Street 1', 'city' => 'Dubai', 'country' => 'AE']);
        $order = Order::create([
            'number' => 'ORD-UAE-REFUND',
            'email' => 'customer@example.com',
            'market' => 'uae',
            'status' => 'fulfilling',
            'payment_status' => 'paid',
            'currency' => 'AED',
            'subtotal' => 100,
            'grand_total' => 100,
            'shipping_address_id' => $address->id,
            'billing_address_id' => $address->id,
        ]);

        return Payment::create([
            'order_id' => $order->id,
            'provider' => 'stripe',
            'status' => 'paid',
            'provider_reference' => 'cs_test_refund',
            'amount' => 100,
            'currency' => 'AED',
        ]);
    }

    private function fakeStripe(string $status = 'succeeded', int $code = 200): void
    {
        Http::fake([
            'https://api.stripe.com/v1/checkout/sessions/*' => Http::response(['id' => 'cs_test_refund', 'payment_intent' => 'pi_test']),
            'https://api.stripe.com/v1/refunds' => Http::response(['id' => 're_test', 'status' => $status, 'error' => ['message' => 'Declined by Stripe']], $code),
        ]);
    }

    public function test_partial_then_full_refund_sends_the_right_money_and_updates_the_order(): void
    {
        $payment = $this->paidPayment();
        $this->fakeStripe();
        $service = app(StripeRefundService::class);

        $service->refund($payment, 30.5, 'Damaged');
        $this->assertSame('paid', $payment->fresh()->status);
        $this->assertSame('partial', $payment->fresh()->refund_status);
        $this->assertSame('fulfilling', $payment->order->fresh()->status);

        $service->refund($payment, 69.5, 'Rest');
        $this->assertSame('refunded', $payment->fresh()->status);
        $this->assertEquals(100.0, (float) $payment->fresh()->refunded_amount);
        $this->assertSame('refunded', $payment->order->fresh()->payment_status);

        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/refunds') && (int) $r['amount'] === 3050
            && $r['payment_intent'] === 'pi_test' && $r->hasHeader('Idempotency-Key', "refund-{$payment->id}-0-3050"));
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/refunds') && (int) $r['amount'] === 6950);
    }

    public function test_a_second_full_refund_sends_nothing(): void
    {
        $payment = $this->paidPayment();
        $this->fakeStripe();
        app(StripeRefundService::class)->refund($payment, 100, 'First click');

        try {
            app(StripeRefundService::class)->refund($payment, 100, 'Second click');
            $this->fail('The second refund should be refused.');
        } catch (RuntimeException) {
        }

        $this->assertCount(1, Http::recorded(fn ($r) => str_ends_with($r->url(), '/refunds')));
    }

    public function test_too_much_or_a_stripe_refusal_changes_nothing(): void
    {
        $payment = $this->paidPayment();
        $this->fakeStripe('failed', 400);

        foreach ([['100.01', 'Only 100.00'], ['50', 'Declined by Stripe']] as [$amount, $message]) {
            try {
                app(StripeRefundService::class)->refund($payment, (float) $amount, 'Test');
                $this->fail('The refund should be refused.');
            } catch (RuntimeException $e) {
                $this->assertStringContainsString($message, $e->getMessage());
            }
        }

        $this->assertSame('paid', $payment->fresh()->status);
        $this->assertEquals(0.0, (float) $payment->fresh()->refunded_amount);
    }

    public function test_only_the_uae_store_shows_the_licensed_business(): void
    {
        $settings = app(MarketSettingsService::class);

        $this->assertSame('1605161', $settings->contact('uae', 'ar')['licence']);
        $this->assertSame('سيمبازو للبيع عبر الإنترنت', $settings->contact('uae', 'ar')['business_name']);
        $this->assertSame('SIMBAZU FOR ONLINE SELLING', $settings->contact('uae', 'en')['business_name']);
        $this->assertNull($settings->contact('ci', 'fr')['licence']);
    }
}

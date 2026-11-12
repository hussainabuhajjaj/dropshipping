<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Infrastructure\Payments\Paystack\PaystackService;
use App\Infrastructure\Payments\Stripe\StripeCheckoutService;
use App\Models\Order;
use App\Models\Payment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

class StripeCheckoutServiceTest extends TestCase
{
    use RefreshDatabase;

    private function uaePayment(string $amount = '109.22', string $currency = 'AED'): Payment
    {
        $order = Order::factory()->create([
            'market' => 'uae',
            'currency' => 'AED',
            'grand_total' => '109.22',
            'status' => 'pending',
            'payment_status' => 'pending',
        ]);

        return Payment::query()->create([
            'order_id' => $order->id,
            'provider' => 'stripe',
            'status' => 'pending',
            'provider_reference' => 'cs_test_'.Str::random(20),
            'amount' => $amount,
            'currency' => $currency,
        ])->load('order');
    }

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'markets.checkout_enabled.uae' => true,
            'services.stripe.secret' => 'sk_test_simbazu',
            'services.stripe.webhook_secret' => 'whsec_simbazu',
        ]);
    }

    public function test_aed_minor_unit_conversion_is_exact(): void
    {
        $this->assertSame(100, StripeCheckoutService::minorUnits('1'));
        $this->assertSame(120, StripeCheckoutService::minorUnits('1.2'));
        $this->assertSame(123, StripeCheckoutService::minorUnits('1.23'));
        $this->assertSame(10922, StripeCheckoutService::minorUnits('109.22'));
    }

    public function test_checkout_session_uses_persisted_payment_amount_and_aed_not_client_values(): void
    {
        $payment = $this->uaePayment();
        Http::fake([
            'https://api.stripe.com/v1/checkout/sessions' => Http::response([
                'id' => 'cs_test_created',
                'url' => 'https://checkout.stripe.test/cs_test_created',
            ]),
        ]);

        $result = app(StripeCheckoutService::class)->createCheckoutSession(
            $payment->order,
            $payment,
            'buyer@example.test',
            'https://simbazu.test/success',
            'https://simbazu.test/cancel',
        );

        $this->assertSame('cs_test_created', $result['id']);
        Http::assertSent(fn ($request) => $request->url() === 'https://api.stripe.com/v1/checkout/sessions'
            && $request['line_items[0][price_data][currency]'] === 'aed'
            && $request['line_items[0][price_data][unit_amount]'] === 10922
            && $request['client_reference_id'] === (string) $payment->id);
    }

    public function test_non_aed_currency_and_payment_order_amount_mismatch_are_rejected(): void
    {
        $service = app(StripeCheckoutService::class);
        $nonAed = $this->uaePayment('109.22', 'XOF');
        $mismatchedAmount = $this->uaePayment('1.00', 'AED');

        try {
            $service->createCheckoutSession($nonAed->order, $nonAed, 'buyer@example.test', 'https://ok.test', 'https://cancel.test');
            $this->fail('A non-AED payment must not be sent to Stripe.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('AED', $exception->getMessage());
        }

        try {
            $service->createCheckoutSession($mismatchedAmount->order, $mismatchedAmount, 'buyer@example.test', 'https://ok.test', 'https://cancel.test');
            $this->fail('A client-influenced amount mismatch must not be sent to Stripe.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('persisted UAE order totals', $exception->getMessage());
        }

        Http::assertNothingSent();
    }

    public function test_missing_stripe_secret_fails_before_any_request(): void
    {
        config(['services.stripe.secret' => '']);
        $payment = $this->uaePayment();

        try {
            app(StripeCheckoutService::class)->createCheckoutSession(
                $payment->order,
                $payment,
                'buyer@example.test',
                'https://ok.test',
                'https://cancel.test',
            );
            $this->fail('Missing Stripe configuration must fail safely.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Stripe credentials are not configured.', $exception->getMessage());
        }

        Http::assertNothingSent();
    }

    public function test_paystack_remains_xof_only_and_rejects_aed(): void
    {
        config([
            'services.paystack.secret_key' => 'sk_test_paystack',
            'services.paystack.public_key' => 'pk_test_paystack',
        ]);
        $payment = $this->uaePayment();

        $this->assertSame('XOF', PaystackService::SUPPORTED_CURRENCY);

        try {
            app(PaystackService::class)->initializeTransaction(
                $payment->order,
                $payment,
                'buyer@example.test',
                'Test Buyer',
            );
            $this->fail('Paystack must reject AED payments.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('Paystack only supports XOF', $exception->getMessage());
        }

        Http::assertNothingSent();
    }

    public function test_paystack_checkout_sends_the_persisted_xof_payment_amount(): void
    {
        config([
            'services.paystack.secret_key' => 'sk_test_paystack',
            'services.paystack.public_key' => 'pk_test_paystack',
        ]);
        $order = Order::factory()->create([
            'currency' => 'XOF',
            'grand_total' => '18900.00',
        ]);
        $payment = Payment::query()->create([
            'order_id' => $order->id,
            'provider' => 'paystack',
            'status' => 'pending',
            'provider_reference' => 'pstk_'.Str::random(20),
            'amount' => '18900.00',
            'currency' => 'XOF',
        ]);
        Http::fake([
            'https://api.paystack.co/transaction/initialize' => Http::response([
                'status' => true,
                'data' => [
                    'authorization_url' => 'https://checkout.paystack.test/authorize',
                    'reference' => $payment->provider_reference,
                ],
            ]),
        ]);

        $result = app(PaystackService::class)->initializeTransaction(
            $order,
            $payment,
            'buyer@example.test',
            'Test Buyer',
        );

        $this->assertSame($payment->provider_reference, $result['reference']);
        Http::assertSent(fn ($request) => $request->url() === 'https://api.paystack.co/transaction/initialize'
            && $request['currency'] === 'XOF'
            && $request['amount'] === 1_890_000);
    }

    public function test_paid_session_requires_matching_currency_amount_and_payment_order_identity(): void
    {
        $payment = $this->uaePayment();
        $service = app(StripeCheckoutService::class);
        $session = $this->paidSession($payment);

        $service->assertPaidSession($payment, $session);

        foreach ([
            ['currency' => 'xof'],
            ['amount_total' => 1],
            ['client_reference_id' => 'another-payment'],
            ['metadata' => ['payment_id' => 'another-payment', 'order_number' => $payment->order->number]],
            ['metadata' => ['payment_id' => (string) $payment->id, 'order_number' => 'another-order']],
            ['payment_status' => 'unpaid'],
            ['status' => 'open'],
        ] as $invalidFields) {
            try {
                $service->assertPaidSession($payment, array_replace_recursive($session, $invalidFields));
                $this->fail('Mismatched Stripe session details must be rejected.');
            } catch (RuntimeException $exception) {
                $this->assertStringContainsString('do not match', $exception->getMessage());
            }
        }
    }

    public function test_webhook_only_marks_payment_paid_after_signed_session_validation(): void
    {
        $payment = $this->uaePayment();
        $session = $this->paidSession($payment);
        $event = [
            'id' => 'evt_test_simbazu',
            'type' => 'checkout.session.completed',
            'data' => ['object' => $session],
        ];
        $payload = json_encode($event, JSON_THROW_ON_ERROR);

        $this->postSignedWebhook($payload, $this->signature($payload))
            ->assertOk()
            ->assertJsonPath('received', true);
        $this->assertDatabaseHas('payments', ['id' => $payment->id, 'status' => 'paid']);
        $this->assertDatabaseHas('orders', [
            'id' => $payment->order_id,
            'status' => 'paid',
            'payment_status' => 'paid',
        ]);

        $pending = $this->uaePayment();
        $invalidEvent = $event;
        $invalidEvent['data']['object'] = $this->paidSession($pending);
        $invalidEvent['data']['object']['amount_total'] = 500;
        $invalidPayload = json_encode($invalidEvent, JSON_THROW_ON_ERROR);

        $this->postSignedWebhook($invalidPayload, $this->signature($invalidPayload))->assertStatus(400);
        $this->assertDatabaseHas('payments', ['id' => $pending->id, 'status' => 'pending']);
        $this->assertDatabaseHas('orders', [
            'id' => $pending->order_id,
            'payment_status' => 'pending',
        ]);
    }

    private function paidSession(Payment $payment): array
    {
        return [
            'id' => $payment->provider_reference,
            'object' => 'checkout.session',
            'mode' => 'payment',
            'status' => 'complete',
            'payment_status' => 'paid',
            'currency' => 'aed',
            'amount_total' => 10922,
            'client_reference_id' => (string) $payment->id,
            'metadata' => [
                'payment_id' => (string) $payment->id,
                'order_number' => $payment->order->number,
            ],
        ];
    }

    private function signature(string $payload): string
    {
        $timestamp = (string) time();
        $digest = hash_hmac('sha256', $timestamp.'.'.$payload, 'whsec_simbazu');

        return 't='.$timestamp.',v1='.$digest;
    }

    private function postSignedWebhook(string $payload, string $signature)
    {
        return $this->call('POST', route('stripe.webhook'), [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_STRIPE_SIGNATURE' => $signature,
        ], $payload);
    }
}

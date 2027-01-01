<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Orders\Models\Order;
use App\Domain\Payments\Models\Payment;
use App\Filament\Resources\OrderResource\Pages\ViewOrder;
use App\Filament\Resources\PaymentResource\Pages\ListPayments;
use App\Models\User;
use App\Notifications\Orders\RefundProcessedNotification;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Tests\TestCase;

class OrderRefundAdminTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.stripe.secret' => 'sk_test_refund', 'services.paystack.secret_key' => 'sk_test_refund']);
        Http::preventStrayRequests();
        Http::fake([
            'https://api.stripe.com/v1/checkout/sessions/*' => Http::response(['id' => 'cs_test', 'payment_intent' => 'pi_test']),
            'https://api.stripe.com/v1/refunds' => Http::response(['id' => 're_test', 'status' => 'succeeded']),
        ]);
        Notification::fake();
        $this->actingAs(User::factory()->create(['role' => 'admin']), config('filament.auth.guard', 'admin'));
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    public function test_a_card_refund_sends_the_money_and_emails_the_customer_in_their_currency(): void
    {
        $order = $this->order('stripe', 'AED');

        Livewire::test(ViewOrder::class, ['record' => $order->getRouteKey()])
            ->assertActionHidden('refund')
            ->callAction('processCardRefund', ['amount' => 30.5, 'reason' => 'Damaged']);

        Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/refunds') && (int) $request['amount'] === 3050);
        $this->assertEquals(30.5, (float) $order->payments()->sole()->refunded_amount);
        $this->assertEmailed('AED 30.50');
    }

    public function test_the_payments_page_refund_also_emails_the_customer(): void
    {
        $order = $this->order('stripe', 'AED');

        Livewire::test(ListPayments::class)
            ->callAction(TestAction::make('refund')->table($order->payments()->sole()), ['amount' => 100, 'reason' => 'Lost']);

        $this->assertSame('refunded', $order->refresh()->status);
        $this->assertEmailed('AED 100.00');
    }

    public function test_a_paid_paystack_order_cannot_be_marked_refunded_without_sending_money(): void
    {
        Livewire::test(ViewOrder::class, ['record' => $this->order('paystack', 'XOF')->getRouteKey()])
            ->assertActionHidden('refund')
            ->assertActionVisible('processCardRefund');
    }

    public function test_an_order_paid_another_way_can_be_marked_refunded(): void
    {
        $order = $this->order('whatsapp', 'XOF');

        Livewire::test(ViewOrder::class, ['record' => $order->getRouteKey()])
            ->assertActionHidden('processCardRefund')
            ->callAction('refund', ['amount' => 5000, 'currency' => 'XOF', 'reason' => 'Paid back in cash', 'force' => false]);

        $this->assertSame('refunded', $order->refresh()->payment_status);
        $this->assertEmailed('XOF 5,000');
        Http::assertNothingSent();
    }

    public function test_no_event_listener_is_registered_twice(): void
    {
        foreach (app('events')->getRawListeners() as $event => $listeners) {
            $names = array_map(fn ($listener) => str_replace('@handle', '', $listener), array_filter($listeners, 'is_string'));
            $this->assertSame(array_values(array_unique($names)), array_values($names), "{$event} runs a listener twice.");
        }
        $this->assertTrue(app('events')->hasListeners(\Illuminate\Auth\Events\Registered::class));
    }

    private function assertEmailed(string $money): void
    {
        Notification::assertSentOnDemandTimes(RefundProcessedNotification::class, 1);
        Notification::assertSentOnDemand(RefundProcessedNotification::class, function ($notification, $channels, $notifiable) use ($money): bool {
            $this->assertStringContainsString($money, implode(' ', $notification->toMail($notifiable)->introLines));

            return $notifiable->routes['mail'] === 'guest@example.com';
        });
    }

    private function order(string $provider, string $currency): Order
    {
        $order = Order::factory()->create([
            'customer_id' => null, 'email' => 'guest@example.com', 'is_guest' => true, 'guest_name' => 'Noor Ali',
            'market' => $currency === 'AED' ? 'uae' : 'ci', 'currency' => $currency,
            'status' => 'fulfilling', 'payment_status' => 'paid', 'grand_total' => $currency === 'AED' ? 100 : 5000,
        ]);
        Payment::create([
            'order_id' => $order->id, 'provider' => $provider, 'status' => 'paid', 'provider_reference' => 'ref_'.$provider,
            'amount' => $order->grand_total, 'currency' => $currency,
        ]);

        return $order;
    }
}

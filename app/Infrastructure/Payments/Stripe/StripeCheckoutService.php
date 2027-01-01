<?php

declare(strict_types=1);

namespace App\Infrastructure\Payments\Stripe;

use App\Domain\Orders\Models\Order;
use App\Domain\Payments\Models\Payment;
use App\Models\Coupon;
use App\Services\Checkout\CheckoutQuoteException;
use App\Services\Coupons\CouponValidator;
use Illuminate\Support\Facades\Http;
use RuntimeException;

final class StripeCheckoutService
{
    public function createCheckoutSession(
        Order $order,
        Payment $payment,
        string $email,
        string $successUrl,
        string $cancelUrl,
    ): array {
        $this->assertUaePayment($order, $payment);
        $secret = $this->secretKey();
        $this->claimOnceOnlyCoupon($order);

        $response = Http::withToken($secret)
            ->asForm()
            ->acceptJson()
            ->timeout(20)
            ->post('https://api.stripe.com/v1/checkout/sessions', [
                'mode' => 'payment',
                'success_url' => $successUrl,
                'cancel_url' => $cancelUrl,
                'customer_email' => $email,
                'client_reference_id' => (string) $payment->id,
                'line_items[0][price_data][currency]' => 'aed',
                'line_items[0][price_data][product_data][name]' => 'Simbazu order '.$order->number,
                'line_items[0][price_data][unit_amount]' => self::minorUnits($payment->amount),
                'line_items[0][quantity]' => 1,
                'metadata[order_number]' => $order->number,
                'metadata[payment_id]' => (string) $payment->id,
            ]);

        $data = $response->json();
        if (! $response->successful() || empty($data['id']) || empty($data['url'])) {
            throw new RuntimeException('Stripe could not create a checkout session.');
        }

        return [
            'id' => (string) $data['id'],
            'url' => (string) $data['url'],
        ];
    }

    /**
     * Every UAE payment page, website or app, is opened here, so a once-only code is checked here.
     * shortcut: two checkouts started in the same second can both pass; lock per coupon if that gets abused.
     */
    private function claimOnceOnlyCoupon(Order $order): void
    {
        $coupon = $order->coupon_code && $order->discount_source === 'coupon'
            ? Coupon::query()->withoutGlobalScope('market')->where('code', $order->coupon_code)->first()
            : null;
        if (! $coupon?->is_one_time_per_customer) {
            return;
        }

        $contact = [$coupon, (string) $order->email, [$order->guest_phone, $order->shippingAddress?->phone], $order->customer];
        $coupons = app(CouponValidator::class);
        $used = $coupons->usedBefore(...$contact);

        if (! $used) {
            // Close payment pages still open for the same code, so only one of them can be paid.
            $openPages = Payment::query()
                ->where('provider', 'stripe')
                ->where('status', 'pending')
                ->whereNotNull('provider_reference')
                ->where('created_at', '>=', now()->subDays(2)) // Stripe closes them itself after 24 hours.
                ->whereIn('order_id', $coupons->ordersUsing(...$contact)->whereKeyNot($order->id)->select('id'))
                ->pluck('provider_reference');

            foreach ($openPages as $sessionId) {
                $used = $used || ! $this->closeCheckoutSession((string) $sessionId);
            }
        }

        if ($used) {
            throw new CheckoutQuoteException(
                __('This code was already used with this email or phone number, so we removed it. Please check the new total and pay again.'),
                CheckoutQuoteException::COUPON_USED,
            );
        }
    }

    /** False when the customer has already completed payment on that page. */
    private function closeCheckoutSession(string $sessionId): bool
    {
        $response = Http::withToken($this->secretKey())
            ->asForm()
            ->acceptJson()
            ->timeout(20)
            ->post('https://api.stripe.com/v1/checkout/sessions/'.rawurlencode($sessionId).'/expire');

        if ($response->successful()) {
            return true;
        }

        return match ($this->retrieveCheckoutSession($sessionId)['status'] ?? null) {
            'expired' => true,
            'complete' => false,
            default => throw new RuntimeException('An earlier Stripe checkout could not be closed.'),
        };
    }

    public function retrieveCheckoutSession(string $sessionId): array
    {
        $response = Http::withToken($this->secretKey())
            ->acceptJson()
            ->timeout(20)
            ->get('https://api.stripe.com/v1/checkout/sessions/'.rawurlencode($sessionId));

        if (! $response->successful() || ! is_array($response->json())) {
            throw new RuntimeException('Stripe checkout session could not be verified.');
        }

        return $response->json();
    }

    /**
     * Confirm a Stripe payment against its live Checkout Session.
     * Returns true once the payment is paid, false while Stripe still reports it unpaid.
     */
    public function confirmPayment(Payment $payment, \App\Domain\Payments\PaymentService $payments): bool
    {
        if ($payment->status === 'paid') {
            return true;
        }

        $session = $this->retrieveCheckoutSession((string) $payment->provider_reference);
        if (($session['payment_status'] ?? null) !== 'paid') {
            return false;
        }

        $this->assertPaidSession($payment, $session);
        $payments->markAsPaid($payment);

        return true;
    }

    public function assertPaidSession(Payment $payment, array $session): void
    {
        $order = $payment->order;
        if (! $order || $payment->provider !== 'stripe' || $order->market !== 'uae') {
            throw new RuntimeException('Stripe session does not belong to a UAE order.');
        }

        $expectedMinor = self::minorUnits($payment->amount);
        $expectedOrderMinor = self::minorUnits($order->grand_total);

        if ($expectedMinor !== $expectedOrderMinor
            || strtoupper((string) $payment->currency) !== 'AED'
            || strtoupper((string) $order->currency) !== 'AED'
            || ($session['payment_status'] ?? null) !== 'paid'
            || ($session['status'] ?? null) !== 'complete'
            || strtoupper((string) ($session['currency'] ?? '')) !== 'AED'
            || ($session['mode'] ?? null) !== 'payment'
            || (int) ($session['amount_total'] ?? -1) !== $expectedMinor
            || (string) ($session['id'] ?? '') !== (string) $payment->provider_reference
            || (string) ($session['client_reference_id'] ?? '') !== (string) $payment->id
            || (string) data_get($session, 'metadata.payment_id', '') !== (string) $payment->id
            || (string) data_get($session, 'metadata.order_number', '') !== (string) $order->number) {
            throw new RuntimeException('Stripe payment details do not match the persisted order.');
        }
    }

    public function validWebhookSignature(string $payload, string $signatureHeader): bool
    {
        $secret = (string) config('services.stripe.webhook_secret');
        if ($secret === '') {
            return false;
        }

        $parts = [];
        foreach (explode(',', $signatureHeader) as $part) {
            [$key, $value] = array_pad(explode('=', trim($part), 2), 2, null);
            if ($key !== null && $value !== null) {
                $parts[$key][] = $value;
            }
        }

        $timestamp = $parts['t'][0] ?? null;
        if (! is_string($timestamp) || ! ctype_digit($timestamp) || abs(time() - (int) $timestamp) > 300) {
            return false;
        }

        $expected = hash_hmac('sha256', $timestamp.'.'.$payload, $secret);
        foreach ($parts['v1'] ?? [] as $candidate) {
            if (hash_equals($expected, $candidate)) {
                return true;
            }
        }

        return false;
    }

    public static function minorUnits(mixed $amount): int
    {
        $value = trim((string) $amount);
        if (! preg_match('/^(\d+)(?:\.(\d{1,2}))?$/', $value, $matches)) {
            throw new RuntimeException('AED payment amount must be a non-negative decimal with at most two places.');
        }

        $fraction = str_pad($matches[2] ?? '', 2, '0');
        $minor = ((int) $matches[1] * 100) + (int) $fraction;
        if ($minor < 1) {
            throw new RuntimeException('Stripe payment amount must be greater than zero.');
        }

        return $minor;
    }

    private function assertUaePayment(Order $order, Payment $payment): void
    {
        if (! (bool) config('markets.checkout_enabled.uae', false)) {
            throw new RuntimeException('UAE checkout is disabled.');
        }

        if ($order->market !== 'uae'
            || strtoupper((string) $order->currency) !== 'AED'
            || $payment->provider !== 'stripe'
            || strtoupper((string) $payment->currency) !== 'AED'
            || self::minorUnits($payment->amount) !== self::minorUnits($order->grand_total)) {
            throw new RuntimeException('Stripe only supports AED payments for persisted UAE order totals.');
        }
    }

    private function secretKey(): string
    {
        $secret = (string) config('services.stripe.secret');
        if ($secret === '') {
            throw new RuntimeException('Stripe credentials are not configured.');
        }

        return $secret;
    }
}

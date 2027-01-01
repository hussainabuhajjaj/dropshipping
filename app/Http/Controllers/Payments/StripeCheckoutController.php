<?php

declare(strict_types=1);

namespace App\Http\Controllers\Payments;

use App\Domain\Payments\PaymentService;
use App\Infrastructure\Payments\Stripe\StripeCheckoutService;
use App\Models\Cart;
use App\Models\Payment;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

final class StripeCheckoutController
{
    /** Intercepted by the app's payment WebView (same link Paystack returns to). */
    public const MOBILE_RETURN_URL = 'simbazu://payment-return';

    public function success(
        Request $request,
        StripeCheckoutService $stripe,
        PaymentService $payments,
    ): RedirectResponse {
        $sessionId = (string) $request->query('session_id', '');
        $payment = Payment::query()
            ->where('provider', 'stripe')
            ->where('provider_reference', $sessionId)
            ->with('order')
            ->first();

        if ($sessionId === '' || ! $payment || ! $payment->order) {
            return redirect()->route('home')->withErrors(['payment' => 'Stripe payment could not be found.']);
        }

        try {
            $session = $stripe->retrieveCheckoutSession($sessionId);
            $stripe->assertPaidSession($payment, $session);
            $payments->markAsPaid($payment);
            $this->clearCustomerCart($payment);
            session()->forget('cart_coupon');

            return redirect()->route('orders.confirmation', ['number' => $payment->order->number])
                ->with('status', 'Payment confirmed successfully.');
        } catch (\Throwable $exception) {
            Log::warning('Stripe checkout return could not confirm payment', [
                'payment_id' => $payment->id,
                'error' => $exception->getMessage(),
            ]);

            return redirect()->route('orders.confirmation', ['number' => $payment->order->number])
                ->with('status', 'Payment is being verified.');
        }
    }

    /**
     * Stripe success/cancel target for the mobile app's payment WebView.
     * Confirms the payment, then hands control back to the app through its fixed return link.
     */
    public function mobileReturn(Request $request, StripeCheckoutService $stripe, PaymentService $payments): RedirectResponse
    {
        $sessionId = (string) $request->query('session_id', '');
        $payment = $sessionId === '' ? null : Payment::query()
            ->where('provider', 'stripe')
            ->where('provider_reference', $sessionId)
            ->with('order')
            ->first();

        if (! $payment || ! $payment->order) {
            return $this->toApp(['status' => $request->boolean('cancelled') ? 'cancelled' : 'failed']);
        }

        $status = 'pending';
        try {
            $status = $stripe->confirmPayment($payment, $payments) ? 'success' : 'pending';
        } catch (\Throwable $exception) {
            Log::warning('Stripe mobile return could not confirm payment', [
                'payment_id' => $payment->id,
                'error' => $exception->getMessage(),
            ]);
        }

        return $this->toApp([
            'status' => $status,
            'provider' => 'stripe',
            'reference' => $sessionId,
            'order_number' => $payment->order->number,
        ]);
    }

    private function toApp(array $query): RedirectResponse
    {
        return redirect()->away(self::MOBILE_RETURN_URL.'?'.http_build_query($query));
    }

    public function webhook(Request $request, StripeCheckoutService $stripe, PaymentService $payments): JsonResponse
    {
        $payload = $request->getContent();
        if (! $stripe->validWebhookSignature($payload, (string) $request->header('Stripe-Signature'))) {
            return response()->json(['message' => 'Invalid Stripe signature.'], 400);
        }

        $event = json_decode($payload, true);
        $type = (string) data_get($event, 'type', '');
        if (! in_array($type, ['checkout.session.completed', 'checkout.session.async_payment_succeeded'], true)) {
            return response()->json(['received' => true]);
        }

        $session = (array) data_get($event, 'data.object', []);
        if (($session['payment_status'] ?? null) !== 'paid') {
            return response()->json(['received' => true]);
        }

        $payment = Payment::query()
            ->where('provider', 'stripe')
            ->where('provider_reference', $session['id'] ?? '')
            ->with('order')
            ->first();

        if (! $payment) {
            return response()->json(['message' => 'Payment not found.'], 404);
        }

        try {
            $stripe->assertPaidSession($payment, $session);
            $payments->markAsPaid($payment);
        } catch (\Throwable $exception) {
            Log::warning('Stripe webhook did not match persisted payment', [
                'payment_id' => $payment->id,
                'event_id' => data_get($event, 'id'),
                'error' => $exception->getMessage(),
            ]);

            return response()->json(['message' => 'Stripe payment details did not match.'], 400);
        }

        return response()->json(['received' => true]);
    }

    private function clearCustomerCart(Payment $payment): void
    {
        $customerId = $payment->order?->customer_id;
        if (! $customerId) {
            return;
        }

        Cart::query()->where('user_id', $customerId)->first()?->emptyCart();
    }
}

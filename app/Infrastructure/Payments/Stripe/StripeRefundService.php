<?php

declare(strict_types=1);

namespace App\Infrastructure\Payments\Stripe;

use App\Domain\Payments\Models\Payment;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

final class StripeRefundService
{
    public function __construct(private readonly StripeCheckoutService $checkout)
    {
    }

    /** Send money back to the customer's card, then record it on the payment and order. */
    public function refund(Payment $payment, float $amount, string $reason, ?int $userId = null): Payment
    {
        return DB::transaction(function () use ($payment, $amount, $reason, $userId): Payment {
            // Locked so two clicks at once cannot both refund the same money.
            $payment = Payment::query()->lockForUpdate()->findOrFail($payment->id);

            if ($payment->provider !== 'stripe' || $payment->status !== 'paid') {
                throw new RuntimeException('Only paid Stripe payments can be refunded.');
            }

            $paid = StripeCheckoutService::minorUnits($payment->amount);
            $before = (int) round((float) $payment->refunded_amount * 100);
            $minor = (int) round($amount * 100);
            if ($minor < 1) {
                throw new RuntimeException('Refund amount must be greater than zero.');
            }
            if ($minor > $paid - $before) {
                throw new RuntimeException('Only '.number_format(($paid - $before) / 100, 2, '.', '').' available to refund.');
            }

            $intent = $this->checkout->retrieveCheckoutSession((string) $payment->provider_reference)['payment_intent'] ?? null;
            if (! is_string($intent) || $intent === '') {
                throw new RuntimeException('Stripe has no captured payment for this order.');
            }

            $response = Http::withToken((string) config('services.stripe.secret'))
                // Same key on a retry, so money is never sent twice if saving below fails.
                ->withHeaders(['Idempotency-Key' => "refund-{$payment->id}-{$before}-{$minor}"])
                ->asForm()
                ->acceptJson()
                ->timeout(20)
                ->post('https://api.stripe.com/v1/refunds', [
                    'payment_intent' => $intent,
                    'amount' => $minor,
                    'metadata[order_number]' => (string) $payment->order?->number,
                    'metadata[reason]' => mb_substr($reason, 0, 500),
                ]);

            if (! $response->successful() || ! in_array($response->json('status'), ['succeeded', 'pending'], true)) {
                Log::error('Stripe refund failed', [
                    'payment_id' => $payment->id,
                    'amount' => $amount,
                    'error' => $response->json('error.message') ?? $response->json('failure_reason'),
                ]);
                throw new RuntimeException((string) ($response->json('error.message') ?? 'Stripe did not accept the refund.'));
            }

            $full = $before + $minor === $paid;
            $payment->update([
                'refunded_amount' => ($before + $minor) / 100,
                'refund_status' => $full ? 'full' : 'partial',
                'refund_reference' => $response->json('id'),
                'refund_reason' => $reason,
                'refunded_by' => $userId,
                'refunded_at' => now(),
                'status' => $full ? 'refunded' : 'paid',
            ]);

            if ($full) {
                $payment->order?->update(['payment_status' => 'refunded', 'status' => 'refunded']);
            }

            return $payment;
        });
    }
}

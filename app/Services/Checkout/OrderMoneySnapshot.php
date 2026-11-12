<?php

declare(strict_types=1);

namespace App\Services\Checkout;

/**
 * Converts an authoritative quote into the immutable money fields stored on an order.
 */
final class OrderMoneySnapshot
{
    /**
     * @return array{market:string,base_currency:string,base_total:string,currency:string,grand_total:string,fx_rate_used:string,fx_rate_source:string,fx_captured_at:string}
     */
    public function fromQuote(CheckoutQuote $quote, float $marketCurrencyDeduction = 0.0): array
    {
        $deduction = round(max(0.0, $marketCurrencyDeduction), 2);
        $grandTotal = round($quote->grandTotal - $deduction, 2);

        if ($grandTotal < 0) {
            throw new CheckoutQuoteException('The order deduction cannot exceed the quoted total.');
        }

        // Use only the quote's captured rate. This deliberately never reads current FX config.
        $baseDeduction = $quote->fxSnapshot->rate > 0
            ? round($deduction / $quote->fxSnapshot->rate, 2)
            : 0.0;

        return [
            'market' => $quote->market,
            'base_currency' => $quote->baseCurrency,
            'base_total' => number_format(max(0.0, $quote->baseTotal - $baseDeduction), 2, '.', ''),
            'currency' => $quote->currency,
            'grand_total' => number_format($grandTotal, 2, '.', ''),
            'fx_rate_used' => number_format($quote->fxSnapshot->rate, 8, '.', ''),
            'fx_rate_source' => $quote->fxSnapshot->source,
            'fx_captured_at' => $quote->fxSnapshot->capturedAt->format('Y-m-d H:i:s'),
        ];
    }
}

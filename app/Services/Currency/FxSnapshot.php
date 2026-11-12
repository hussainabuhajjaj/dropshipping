<?php

declare(strict_types=1);

namespace App\Services\Currency;

use DateTimeImmutable;
use InvalidArgumentException;

final class FxSnapshot
{
    public readonly string $baseCurrency;

    public readonly string $quoteCurrency;

    public readonly float $rate;

    public readonly string $source;

    public readonly DateTimeImmutable $capturedAt;

    public function __construct(
        string $baseCurrency,
        string $quoteCurrency,
        float $rate,
        string $source,
        DateTimeImmutable $capturedAt,
    ) {
        $base = strtoupper(trim($baseCurrency));
        $quote = strtoupper(trim($quoteCurrency));
        $source = trim($source);

        if ($base === '' || $quote === '') {
            throw new InvalidArgumentException('FX snapshot currencies must not be empty.');
        }

        if (! is_finite($rate) || $rate <= 0) {
            throw new CurrencyRateException("FX snapshot rate for {$base} -> {$quote} must be greater than zero.");
        }

        if ($source === '') {
            throw new InvalidArgumentException('FX snapshot source must not be empty.');
        }

        $this->baseCurrency = $base;
        $this->quoteCurrency = $quote;
        $this->rate = $rate;
        $this->source = $source;
        $this->capturedAt = $capturedAt;
    }

    /**
     * @return array{base_currency: string, quote_currency: string, rate: float, source: string, captured_at: string}
     */
    public function toArray(): array
    {
        return [
            'base_currency' => $this->baseCurrency,
            'quote_currency' => $this->quoteCurrency,
            'rate' => $this->rate,
            'source' => $this->source,
            'captured_at' => $this->capturedAt->format(DATE_ATOM),
        ];
    }
}

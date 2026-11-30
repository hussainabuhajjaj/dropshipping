<?php

declare(strict_types=1);

namespace App\Services\Currency;

use DateTimeImmutable;
use InvalidArgumentException;

final class MarketMoneyService
{
    public const BASE_CURRENCY = 'USD';

    public const SOURCE_CONFIG = 'config';

    public function __construct(private readonly CurrencyConversionService $converter) {}

    public function currencyForMarket(string $market): string
    {
        $market = $this->marketKey($market);
        $currency = strtoupper(trim((string) config("markets.markets.{$market}.currency", '')));

        if ($currency === '') {
            throw new InvalidArgumentException("Market {$market} does not define a currency.");
        }

        $supported = array_map(
            static fn (mixed $code): string => strtoupper(trim((string) $code)),
            (array) config('currency.supported', [])
        );

        if (! in_array($currency, $supported, true)) {
            throw new InvalidArgumentException("Currency {$currency} for market {$market} is not supported.");
        }

        return $currency;
    }

    public function currencyForCountry(string $country): string
    {
        $country = strtoupper(trim($country));

        if ($country === '') {
            throw new InvalidArgumentException('Market country must not be empty.');
        }

        foreach ((array) config('markets.markets', []) as $market => $definition) {
            $countries = array_map(
                static fn (mixed $code): string => strtoupper(trim((string) $code)),
                (array) ($definition['countries'] ?? [])
            );

            if (in_array($country, $countries, true)) {
                return $this->currencyForMarket((string) $market);
            }
        }

        throw new InvalidArgumentException("No market is configured for country {$country}.");
    }

    public function convertFromUsd(float $amount, string $market): float
    {
        if (! is_finite($amount)) {
            throw new InvalidArgumentException('Amount to convert must be a finite number.');
        }

        return (float) $this->converter->convertAmount(
            $amount,
            self::BASE_CURRENCY,
            $this->currencyForMarket($market)
        );
    }

    public function tryConvertFromUsd(float $amount, string $market): ?float
    {
        try {
            return $this->convertFromUsd($amount, $market);
        } catch (CurrencyRateException|InvalidArgumentException $exception) {
            return null;
        }
    }

    /**
     * @return array{market: string, code: string, symbol: string, decimals: int}
     */
    public function metadataForMarket(string $market): array
    {
        $market = $this->marketKey($market);
        $currency = $this->currencyForMarket($market);
        $metadata = $this->currencyMetadata($currency);

        return [
            'market' => $market,
            'code' => $metadata['code'],
            'symbol' => $metadata['symbol'],
            'decimals' => $metadata['decimals'],
        ];
    }

    /**
     * @return array{code: string, symbol: string, decimals: int}
     */
    public function currencyMetadata(string $currency): array
    {
        $currency = $this->normalizeSupportedCurrency($currency);

        return [
            'code' => $currency,
            'symbol' => (string) config("currency.symbols.{$currency}", $currency),
            'decimals' => $this->decimalsForCurrency($currency),
        ];
    }

    public function format(float $amount, string $market): string
    {
        $metadata = $this->metadataForMarket($market);

        return number_format($amount, $metadata['decimals'], '.', ',').' '.$metadata['symbol'];
    }

    /**
     * @return array{amount: float, currency: string, formatted: string, symbol: string, decimals: int, market: string}
     */
    public function presentFromUsd(float $amount, string $market): array
    {
        $converted = $this->convertFromUsd($amount, $market);
        $metadata = $this->metadataForMarket($market);

        return [
            'amount' => $converted,
            'currency' => $metadata['code'],
            'formatted' => number_format($converted, $metadata['decimals'], '.', ',').' '.$metadata['symbol'],
            'symbol' => $metadata['symbol'],
            'decimals' => $metadata['decimals'],
            'market' => $metadata['market'],
        ];
    }

    public function fxSnapshotForMarket(string $market): FxSnapshot
    {
        $market = $this->marketKey($market);
        $quoteCurrency = $this->currencyForMarket($market);

        return new FxSnapshot(
            self::BASE_CURRENCY,
            $quoteCurrency,
            $this->converter->rate(self::BASE_CURRENCY, $quoteCurrency),
            self::SOURCE_CONFIG,
            new DateTimeImmutable('now')
        );
    }

    private function marketKey(string $market): string
    {
        $key = strtolower(trim($market));

        if ($key === '' || ! is_array(config("markets.markets.{$key}"))) {
            throw new InvalidArgumentException("Unsupported market {$market}.");
        }

        return $key;
    }

    private function normalizeSupportedCurrency(string $currency): string
    {
        $currency = strtoupper(trim($currency));

        if ($currency === '') {
            throw new InvalidArgumentException('Currency code must not be empty.');
        }

        $normalized = $this->converter->normalize($currency);
        $supported = array_map(
            static fn (mixed $code): string => strtoupper(trim((string) $code)),
            (array) config('currency.supported', [])
        );

        if (! in_array($normalized, $supported, true)) {
            throw new InvalidArgumentException("Currency {$normalized} is not supported.");
        }

        return $normalized;
    }

    private function decimalsForCurrency(string $currency): int
    {
        $configured = config("currency.decimals.{$currency}");

        if (! is_numeric($configured)) {
            throw new InvalidArgumentException("Decimal precision for {$currency} is not configured.");
        }

        $decimals = (int) $configured;

        if ($decimals < 0) {
            throw new InvalidArgumentException("Decimal precision for {$currency} must not be negative.");
        }

        return $decimals;
    }
}

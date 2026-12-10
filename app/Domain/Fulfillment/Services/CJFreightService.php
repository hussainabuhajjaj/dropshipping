<?php

declare(strict_types=1);

namespace App\Domain\Fulfillment\Services;

use App\Infrastructure\Fulfillment\Clients\CJDropshippingClient;
use App\Domain\Fulfillment\Exceptions\FulfillmentException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class CJFreightService
{
    public function __construct(private readonly CJDropshippingClient $client)
    {
    }

    /**
     * Calculate shipping quote for a destination and line items.
     *
     * @param array{country:string,province?:string,city?:string,zip?:string} $destination
     * @param array<int,array{sku:string,quantity:int,weight?:float}> $items
     * @param array $options Additional CJ payload fields (warehouseId, logisticsType, shippingMethod, etc.)
     */
    public function quote(array $destination, array $items, array $options = []): array
    {
        $products = collect($items)
            ->map(function (array $item) {
                return [
                    'quantity' => (int) ($item['quantity'] ?? 0),
                    'vid' => $item['vid'] ?? null,
                ];
            })
            ->filter(fn (array $p) => $p['quantity'] > 0 && ! empty($p['vid']))
            ->values()
            ->all();

        if (empty($products)) {
            throw new FulfillmentException('CJ freight quote failed: no variant IDs available for freight calculation.');
        }

        $payload = array_merge([
            'startCountryCode' => strtoupper((string) ($options['from_country'] ?? $options['from_country_code'] ?? $options['ship_from'] ?? 'CN')),
            'endCountryCode' => strtoupper((string) $destination['country']),
            'zip' => $destination['zip'] ?? null,
            'products' => $products,
        ], Arr::only($options, ['taxId', 'houseNumber', 'iossNumber']));

        try {
            $data = $this->callFreight($payload);

            // Normalize into list of options: logisticName, price, estimatedDays
            $normalized = collect(is_array($data) ? $data : [])
                ->map(function ($entry) {
                    $logistic = $entry['logisticName'] ?? $entry['logisticsName'] ?? $entry['shippingMethodName'] ?? null;
                    $price = null;
                    $currency = null;

                    if (is_numeric($entry['logisticPrice'] ?? null)) {
                        $price = (float) $entry['logisticPrice'];
                        $currency = 'USD';
                    } elseif (is_numeric($entry['totalPostageFee'] ?? null)) {
                        $price = (float) $entry['totalPostageFee'];
                        $currency = 'USD';
                    } else {
                        $legacyCurrency = strtoupper((string) ($entry['currency'] ?? $entry['currencyCode'] ?? 'USD'));
                        if ($legacyCurrency === 'USD') {
                            $legacyAmount = $entry['freight'] ?? $entry['price'] ?? null;
                            if (is_numeric($legacyAmount)) {
                                $price = (float) $legacyAmount;
                                $currency = 'USD';
                            }
                        }
                    }

                    $priceCny = is_numeric($entry['logisticPriceCn'] ?? null)
                        ? (float) $entry['logisticPriceCn']
                        : null;
                    $minDays = $entry['dayMin'] ?? $entry['minDay'] ?? null;
                    $maxDays = $entry['dayMax'] ?? $entry['maxDay'] ?? null;
                    $eta = null;
                    if (is_numeric($minDays) || is_numeric($maxDays)) {
                        $eta = [
                            'min' => $minDays !== null ? (int) $minDays : null,
                            'max' => $maxDays !== null ? (int) $maxDays : null,
                        ];
                    } elseif (! empty($entry['logisticAging'] ?? $entry['deliveryTime'] ?? null)) {
                        $eta = ['label' => (string) ($entry['logisticAging'] ?? $entry['deliveryTime'])];
                    }

                    return array_filter([
                        'logisticName' => $logistic,
                        'price' => $price,
                        'currency' => $currency,
                        'price_cny' => $priceCny,
                        'price_cny_currency' => $priceCny !== null ? 'CNY' : null,
                        'estimatedDays' => $eta,
                        'raw' => $entry,
                    ], fn ($v) => $v !== null);
                })
                ->filter(fn ($opt) => array_key_exists('logisticName', $opt) && array_key_exists('price', $opt))
                ->values()
                ->all();

            return $normalized;
        } catch (\Throwable $e) {
            Log::warning('CJ freight quote failed', [
                'payload' => $payload,
                'error' => $e->getMessage(),
            ]);
            throw new FulfillmentException('CJ freight quote failed: ' . $e->getMessage(), 0, $e);
        }
    }

    private function callFreight(array $payload): array
    {
        // Each quote costs CJ API points (daily cap); carts re-quote on every view, so reuse a recent answer.
        $cacheKey = 'cj:freight:'.md5((string) json_encode($payload));
        $cached = Cache::get($cacheKey);
        if (is_array($cached) && $cached !== []) {
            return $cached;
        }

        $response = $this->client->freightCalculate($payload);

        $data = $response->data ?? [];
        if (! is_array($data)) {
            throw new FulfillmentException('CJ freight quote error: invalid response data type.');
        }

        if ($data !== []) {
            Cache::put($cacheKey, $data, now()->addHours(6));
        }

        return $data;
    }
}

<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Domain\Fulfillment\Exceptions\FulfillmentException;
use App\Domain\Fulfillment\Services\CJFreightService;
use App\Infrastructure\Fulfillment\Clients\CJDropshippingClient;
use App\Services\Api\ApiResponse;
use Tests\TestCase;

class CJFreightServiceTest extends TestCase
{
    public function test_real_cj_response_normalizes_usd_cny_and_aging_separately(): void
    {
        $client = $this->createMock(CJDropshippingClient::class);
        $client->expects($this->once())
            ->method('freightCalculate')
            ->with([
                'startCountryCode' => 'CN',
                'endCountryCode' => 'AE',
                'zip' => '00000',
                'products' => [['quantity' => 1, 'vid' => 'redacted-variant']],
            ])
            ->willReturn(ApiResponse::success([[
                'logisticName' => 'CJPacket Eub',
                'logisticPrice' => 6.02,
                'logisticPriceCn' => 37.26,
                'totalPostageFee' => 6.02,
                'logisticAging' => '7-12',
            ]]));

        $options = (new CJFreightService($client))->quote(
            ['country' => 'AE', 'province' => 'Dubai', 'city' => 'Dubai', 'zip' => '00000'],
            [['vid' => 'redacted-variant', 'quantity' => 1]],
        );

        $this->assertCount(1, $options);
        $this->assertSame(6.02, $options[0]['price']);
        $this->assertSame('USD', $options[0]['currency']);
        $this->assertSame(37.26, $options[0]['price_cny']);
        $this->assertSame('CNY', $options[0]['price_cny_currency']);
        $this->assertSame('7-12', $options[0]['estimatedDays']['label']);
    }

    public function test_identical_quotes_reuse_the_cached_cj_answer(): void
    {
        $client = $this->createMock(CJDropshippingClient::class);
        $client->expects($this->once())
            ->method('freightCalculate')
            ->willReturn(ApiResponse::success([[
                'logisticName' => 'CJPacket Eub',
                'logisticPrice' => 6.02,
                'logisticAging' => '7-12',
            ]]));
        $service = new CJFreightService($client);

        $first = $service->quote(['country' => 'CI'], [['vid' => 'cache-variant', 'quantity' => 2]]);
        $second = $service->quote(['country' => 'CI'], [['vid' => 'cache-variant', 'quantity' => 2]]);

        $this->assertSame($first, $second);
    }

    public function test_total_postage_fee_is_used_when_usd_logistic_price_is_missing(): void
    {
        $client = $this->clientReturning([[
            'logisticName' => 'CJPacket Eub',
            'totalPostageFee' => 8.75,
            'logisticAging' => '9-14',
        ]]);

        $options = (new CJFreightService($client))->quote(
            ['country' => 'AE'],
            [['vid' => 'redacted-variant', 'quantity' => 1]],
        );

        $this->assertSame(8.75, $options[0]['price']);
        $this->assertSame('USD', $options[0]['currency']);
    }

    public function test_cny_only_amount_is_never_accepted_as_usd_freight(): void
    {
        $client = $this->clientReturning([[
            'logisticName' => 'CJPacket Eub',
            'logisticPriceCn' => 37.26,
            'logisticAging' => '7-12',
        ]]);

        $options = (new CJFreightService($client))->quote(
            ['country' => 'AE'],
            [['vid' => 'redacted-variant', 'quantity' => 1]],
        );

        $this->assertSame([], $options);
    }

    public function test_legacy_usd_freight_response_shapes_remain_supported(): void
    {
        $client = $this->clientReturning([
            ['logisticName' => 'Legacy freight', 'freight' => 4.25, 'currency' => 'USD', 'deliveryTime' => '5-8'],
            ['logisticName' => 'Legacy price', 'price' => 5.50, 'currencyCode' => 'USD'],
        ]);

        $options = (new CJFreightService($client))->quote(
            ['country' => 'AE'],
            [['vid' => 'redacted-variant', 'quantity' => 1]],
        );

        $this->assertSame([4.25, 5.50], array_column($options, 'price'));
        $this->assertSame(['USD', 'USD'], array_column($options, 'currency'));
        $this->assertSame('5-8', $options[0]['estimatedDays']['label']);
    }

    public function test_non_usd_legacy_price_is_not_reinterpreted_as_usd(): void
    {
        $client = $this->clientReturning([[
            'logisticName' => 'Unexpected currency',
            'price' => 37.26,
            'currency' => 'CNY',
        ]]);

        $options = (new CJFreightService($client))->quote(
            ['country' => 'AE'],
            [['vid' => 'redacted-variant', 'quantity' => 1]],
        );

        $this->assertSame([], $options);
    }

    public function test_empty_result_is_not_retried_with_an_invalid_tip_payload(): void
    {
        $client = $this->createMock(CJDropshippingClient::class);
        $client->expects($this->once())
            ->method('freightCalculate')
            ->willReturn(ApiResponse::success([]));

        $options = (new CJFreightService($client))->quote(
            ['country' => 'AE'],
            [['vid' => 'redacted-variant', 'quantity' => 1]],
        );

        $this->assertSame([], $options);
    }

    public function test_malformed_response_fails_closed(): void
    {
        $client = $this->createMock(CJDropshippingClient::class);
        $client->expects($this->once())
            ->method('freightCalculate')
            ->willReturn(ApiResponse::success('malformed'));

        try {
            (new CJFreightService($client))->quote(
                ['country' => 'AE'],
                [['vid' => 'redacted-variant', 'quantity' => 1]],
            );
            $this->fail('Malformed freight data must fail closed.');
        } catch (FulfillmentException $exception) {
            $this->assertStringContainsString('invalid response data type', $exception->getMessage());
        }
    }

    /** @param array<int, array<string, mixed>> $data */
    private function clientReturning(array $data): CJDropshippingClient
    {
        $client = $this->createMock(CJDropshippingClient::class);
        $client->expects($this->once())
            ->method('freightCalculate')
            ->willReturn(ApiResponse::success($data));

        return $client;
    }
}

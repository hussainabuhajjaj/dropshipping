<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\Currency\CurrencyConversionService;
use App\Services\Currency\CurrencyRateException;
use App\Services\Currency\CustomerMoneyPresenter;
use App\Services\Currency\MarketMoneyService;
use App\Services\User\UserPreferenceService;
use App\Support\StorefrontMarket;
use DateTimeImmutable;
use InvalidArgumentException;
use Tests\TestCase;

class MarketMoneyServiceTest extends TestCase
{
    private function service(): MarketMoneyService
    {
        return app(MarketMoneyService::class);
    }

    private function configureCurrencyFixtures(): void
    {
        config()->set('currency.base', 'USD');
        config()->set('currency.rates.USD_XOF', 600);
        config()->set('currency.rates.USD_AED', 4.0);
        config()->set('currency.decimals.USD', 2);
        config()->set('currency.decimals.XOF', 0);
        config()->set('currency.decimals.AED', 2);
    }

    public function test_market_to_currency_mapping_is_explicit(): void
    {
        $service = $this->service();

        $this->assertSame('XOF', $service->currencyForMarket('ci'));
        $this->assertSame('AED', $service->currencyForMarket('uae'));
        $this->assertSame('XOF', $service->currencyForCountry('CI'));
        $this->assertSame('AED', $service->currencyForCountry('AE'));
    }

    public function test_unknown_market_fails_explicitly(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Unsupported market');

        $this->service()->currencyForMarket('us');
    }

    public function test_unknown_country_fails_instead_of_defaulting_to_ci(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('No market is configured for country US');

        $this->service()->currencyForCountry('US');
    }

    public function test_usd_to_xof_keeps_existing_behavior(): void
    {
        $this->configureCurrencyFixtures();

        $service = $this->service();

        $this->assertSame(6000.0, $service->convertFromUsd(10.0, 'ci'));
        $this->assertSame(6150.0, app(CurrencyConversionService::class)->convertUsdToXof(10.25));
    }

    public function test_usd_to_aed_uses_the_configured_operating_rate(): void
    {
        $this->configureCurrencyFixtures();

        $service = $this->service();

        $this->assertSame(40.0, $service->convertFromUsd(10.0, 'uae'));
        $this->assertSame(41.0, app(CurrencyConversionService::class)->convertUsdToAed(10.25));
    }

    public function test_missing_aed_rate_fails_without_xof_fallback(): void
    {
        $this->configureCurrencyFixtures();
        config()->set('currency.rates.USD_AED', null);

        try {
            $this->service()->convertFromUsd(10.0, 'uae');
            $this->fail('Expected the missing AED rate to fail explicitly.');
        } catch (CurrencyRateException $exception) {
            $this->assertStringContainsString('USD_AED', $exception->getMessage());
            $this->assertStringNotContainsString('XOF', $exception->getMessage());
        }

        $this->assertSame(6000.0, $this->service()->convertFromUsd(10.0, 'ci'));
    }

    public function test_invalid_aed_rate_fails_without_zero_or_xof_fallback(): void
    {
        $this->configureCurrencyFixtures();
        config()->set('currency.rates.USD_AED', 0);

        $this->expectException(CurrencyRateException::class);
        $this->expectExceptionMessage('USD_AED');

        $this->service()->convertFromUsd(10.0, 'uae');
    }

    public function test_decimal_rules_are_currency_specific(): void
    {
        $this->configureCurrencyFixtures();

        $service = $this->service();

        $this->assertSame(0, $service->metadataForMarket('ci')['decimals']);
        $this->assertSame(2, $service->metadataForMarket('uae')['decimals']);
        $this->assertSame('1,234 FCFA', $service->format(1234.4, 'ci'));
        $this->assertSame('12.50 AED', $service->format(12.5, 'uae'));
    }

    public function test_ci_and_uae_cannot_accidentally_resolve_each_others_currency(): void
    {
        $this->configureCurrencyFixtures();

        $service = $this->service();

        $this->assertSame('XOF', $service->metadataForMarket('ci')['code']);
        $this->assertSame('AED', $service->metadataForMarket('uae')['code']);

        $ciAmount = $service->convertFromUsd(10.0, 'ci');
        $uaeAmount = $service->convertFromUsd(10.0, 'uae');

        $this->assertSame(6000.0, $ciAmount);
        $this->assertSame(40.0, $uaeAmount);
        $this->assertNotSame($ciAmount, $uaeAmount);
    }

    public function test_fx_snapshot_exposes_the_configured_rate_and_source(): void
    {
        $this->configureCurrencyFixtures();

        $snapshot = $this->service()->fxSnapshotForMarket('uae');

        $this->assertSame('USD', $snapshot->baseCurrency);
        $this->assertSame('AED', $snapshot->quoteCurrency);
        $this->assertSame(4.0, $snapshot->rate);
        $this->assertSame('config', $snapshot->source);
        $this->assertInstanceOf(DateTimeImmutable::class, $snapshot->capturedAt);

        $array = $snapshot->toArray();
        $this->assertSame('USD', $array['base_currency']);
        $this->assertSame('AED', $array['quote_currency']);
        $this->assertSame(4.0, $array['rate']);
        $this->assertSame('config', $array['source']);
        $this->assertNotEmpty($array['captured_at']);
    }

    public function test_presenter_defaults_to_xof_and_can_request_aed(): void
    {
        $this->configureCurrencyFixtures();

        $presenter = app(CustomerMoneyPresenter::class);

        $default = $presenter->present(10.0, 'USD');
        $this->assertSame('XOF', $default['currency']);
        $this->assertSame(6000.0, $default['amount']);
        $this->assertSame('6,000', $default['formatted']);

        $aed = $presenter->present(10.0, 'USD', null, 'AED');
        $this->assertSame('AED', $aed['currency']);
        $this->assertSame(40.0, $aed['amount']);
        $this->assertSame('40.00', $aed['formatted']);
    }

    public function test_currency_layer_does_not_modify_product_or_variant_prices_or_pricing_meta(): void
    {
        $this->configureCurrencyFixtures();

        $pricingMeta = [
            'weight_kg' => 1.0,
            'cj_shipping' => 2.0,
            'external_shipping' => 3.0,
            'margin_used' => 0.45,
        ];

        $product = Product::factory()->create([
            'selling_price' => 26.10,
            'cost_price' => 10.0,
            'currency' => 'USD',
            'pricing_meta' => $pricingMeta,
        ]);

        $variant = ProductVariant::factory()->create([
            'product_id' => $product->id,
            'price' => 31.50,
            'currency' => 'USD',
        ]);

        $this->service()->presentFromUsd(26.10, 'uae');

        $product->refresh();
        $variant->refresh();

        $this->assertSame(26.10, (float) $product->selling_price);
        $this->assertSame(10.0, (float) $product->cost_price);
        $this->assertSame('USD', $product->currency);
        $this->assertEquals($pricingMeta, $product->pricing_meta);

        $this->assertSame(31.50, (float) $variant->price);
        $this->assertSame('USD', $variant->currency);
    }

    public function test_uae_checkout_flag_remains_disabled(): void
    {
        config()->set('markets.checkout_enabled.ci', true);
        config()->set('markets.checkout_enabled.uae', false);

        $this->assertTrue(StorefrontMarket::checkoutEnabledForMarket('ci'));
        $this->assertFalse(StorefrontMarket::checkoutEnabledForMarket('uae'));
    }

    public function test_preference_payload_does_not_expose_unconfigured_aed_or_selectable_aed(): void
    {
        config()->set('currency.rates.USD_AED', null);

        $preferences = app(UserPreferenceService::class);

        $this->assertSame(['XOF'], $preferences->getAvailableCurrencies());
        $this->assertArrayNotHasKey('USD_AED', $preferences->getCurrencyRates());
    }
}

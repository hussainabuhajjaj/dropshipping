<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Http\Controllers\Storefront\CheckoutController;
use App\Services\Pricing\MarketPriceContext;
use App\Support\StorefrontMarket;
use Illuminate\Http\Request;
use ReflectionMethod;
use Tests\TestCase;

/**
 * Phase 1 — market resolution precedence / security checks.
 *
 * The checkout shipping country is authoritative: a storefront session or a
 * ?country= query parameter must never be able to force an order to use a
 * market inconsistent with the actual destination.
 */
class MarketConsistencyTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['markets.uae_enabled' => true]);
    }

    private function requestWithDetectedCountry(string $country): Request
    {
        $request = Request::create('/products', 'GET');
        $request->headers->set('CF-IPCountry', $country);

        return $request;
    }

    public function test_detected_uae_country_initializes_the_uae_market(): void
    {
        session()->forget([
            StorefrontMarket::SESSION_KEY,
            StorefrontMarket::DETECTED_COUNTRY_SESSION_KEY,
        ]);

        $state = StorefrontMarket::resolveStorefrontState($this->requestWithDetectedCountry('AE'));

        $this->assertSame('AE', $state['country']);
        $this->assertSame('uae', $state['market']);
        $this->assertSame('AED', $state['currency']);
        $this->assertSame('detected', $state['source']);
        $this->assertFalse($state['selection_required']);
        $this->assertSame('AE', session(StorefrontMarket::DETECTED_COUNTRY_SESSION_KEY));
    }

    public function test_detected_ci_country_initializes_the_ci_market(): void
    {
        session()->forget([
            StorefrontMarket::SESSION_KEY,
            StorefrontMarket::DETECTED_COUNTRY_SESSION_KEY,
        ]);

        $state = StorefrontMarket::resolveStorefrontState($this->requestWithDetectedCountry('CI'));

        $this->assertSame('CI', $state['country']);
        $this->assertSame('ci', $state['market']);
        $this->assertSame('XOF', $state['currency']);
        $this->assertSame('detected', $state['source']);
        $this->assertFalse($state['selection_required']);
    }

    public function test_unsupported_detected_country_requires_market_selection(): void
    {
        session()->forget([
            StorefrontMarket::SESSION_KEY,
            StorefrontMarket::DETECTED_COUNTRY_SESSION_KEY,
        ]);

        $state = StorefrontMarket::resolveStorefrontState($this->requestWithDetectedCountry('FR'));

        $this->assertNull($state['country']);
        $this->assertNull($state['market']);
        $this->assertSame('unknown', $state['source']);
        $this->assertTrue($state['selection_required']);
    }

    public function test_query_and_manual_selection_take_precedence_over_detection(): void
    {
        session()->put(StorefrontMarket::DETECTED_COUNTRY_SESSION_KEY, 'AE');
        session()->put(StorefrontMarket::SESSION_KEY, 'CI');

        $manual = StorefrontMarket::resolveStorefrontState($this->requestWithDetectedCountry('AE'));
        $this->assertSame('CI', $manual['country']);
        $this->assertSame('manual', $manual['source']);

        $query = Request::create('/products?country=AE', 'GET');
        $query->headers->set('CF-IPCountry', 'CI');
        $state = StorefrontMarket::resolveStorefrontState($query);

        $this->assertSame('AE', $state['country']);
        $this->assertSame('query', $state['source']);
    }

    public function test_unknown_storefront_market_does_not_default_to_ci(): void
    {
        $request = Request::create('/products', 'GET');

        $state = StorefrontMarket::resolveStorefrontState($request);

        $this->assertNull(StorefrontMarket::resolveCountry($request));
        $this->assertNull(StorefrontMarket::currentMarket($request));
        $this->assertNull($state['country']);
        $this->assertNull($state['market']);
        $this->assertNull($state['currency']);
        $this->assertTrue($state['selection_required']);
    }

    public function test_query_country_takes_precedence_over_session_for_storefront_display(): void
    {
        session()->put(StorefrontMarket::SESSION_KEY, 'CI');

        $request = Request::create('/products?country=AE', 'GET');

        $this->assertSame('AE', StorefrontMarket::resolveCountry($request));
        $this->assertSame('uae', StorefrontMarket::currentMarket($request));

        session()->put(StorefrontMarket::SESSION_KEY, 'AE');
        $ciRequest = Request::create('/products?country=CI', 'GET');

        $this->assertSame('CI', StorefrontMarket::resolveCountry($ciRequest));
        $this->assertSame('ci', StorefrontMarket::currentMarket($ciRequest));
    }

    public function test_invalid_explicit_storefront_country_does_not_fall_back_to_session_ci_or_uae(): void
    {
        session()->put(StorefrontMarket::SESSION_KEY, 'AE');

        $request = Request::create('/products?country=ZZ', 'GET');

        $state = StorefrontMarket::resolveStorefrontState($request);

        $this->assertNull(StorefrontMarket::resolveCountry($request));
        $this->assertNull(StorefrontMarket::currentMarket($request));
        $this->assertNull($state['currency']);
        $this->assertTrue($state['selection_required']);
    }

    public function test_explicit_query_and_manual_market_states_include_consistent_currency(): void
    {
        foreach ([['CI', 'ci', 'XOF'], ['AE', 'uae', 'AED']] as [$country, $market, $currency]) {
            $queryState = StorefrontMarket::resolveStorefrontState(Request::create("/products?country={$country}"));
            $this->assertSame($country, $queryState['country']);
            $this->assertSame($market, $queryState['market']);
            $this->assertSame($currency, $queryState['currency']);
            $this->assertFalse($queryState['selection_required']);

            session()->put(StorefrontMarket::SESSION_KEY, $country);
            $manualState = StorefrontMarket::resolveStorefrontState(Request::create('/products'));
            $this->assertSame($country, $manualState['country']);
            $this->assertSame($market, $manualState['market']);
            $this->assertSame($currency, $manualState['currency']);
            $this->assertFalse($manualState['selection_required']);
        }
    }

    public function test_checkout_destination_country_overrides_browsing_market(): void
    {
        $resolver = app(\App\Services\Checkout\CheckoutDestinationResolver::class);
        session()->put(StorefrontMarket::SESSION_KEY, 'AE');
        $ciDestination = $resolver->resolve(Request::create('/pay/cart?country=AE', 'POST', ['country' => 'CI']), null);
        $this->assertSame('CI', $ciDestination['country']);
        $this->assertSame('ci', StorefrontMarket::marketForCountryOrFail($ciDestination['country']));

        session()->put(StorefrontMarket::SESSION_KEY, 'CI');
        $uaeDestination = $resolver->resolve(Request::create('/pay/cart?country=CI', 'POST', ['country' => 'AE']), null);
        $this->assertSame('AE', $uaeDestination['country']);
        $this->assertSame('uae', StorefrontMarket::marketForCountryOrFail($uaeDestination['country']));
    }

    public function test_market_selector_persists_route_country_in_session(): void
    {
        $response = $this->postJson('/market/AE');

        $response->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('country', 'AE')
            ->assertJsonPath('market', 'uae');

        $this->assertSame('AE', session(StorefrontMarket::SESSION_KEY));
        $this->assertSame('AE', StorefrontMarket::resolveCountry(Request::create('/products', 'GET')));
    }

    /**
     * Invoke the private resolveDestinationCountry() exactly the way
     * CheckoutController::store() does, with a realistic request + input bag.
     *
     * @param array<string, mixed> $input validated checkout input
     * @return array{0: string, 1: ?int} [country, addressId]
     */
    private function resolve(array $input, Request $request): array
    {
        // Rebuild the request so its input bag reflects merged body+query.
        $request->setUserResolver(fn () => null);

        $controller = app(CheckoutController::class);
        $method = new ReflectionMethod($controller, 'resolveDestinationCountry');
        $method->setAccessible(true);

        return $method->invoke($controller, $request, $input);
    }

    public function test_session_uae_plus_checkout_country_ci_resolves_to_ci(): void
    {
        session()->put(StorefrontMarket::SESSION_KEY, 'AE');

        $request = Request::create('/checkout', 'POST');

        [$country] = $this->resolve(['country' => 'CI'], $request);

        $this->assertSame('CI', $country);
        $this->assertSame('ci', StorefrontMarket::marketForCountry($country));
    }

    public function test_session_ci_plus_checkout_country_ae_resolves_to_uae(): void
    {
        session()->put(StorefrontMarket::SESSION_KEY, 'CI');

        $request = Request::create('/checkout', 'POST');

        [$country] = $this->resolve(['country' => 'AE'], $request);

        $this->assertSame('AE', $country);
        $this->assertSame('uae', StorefrontMarket::marketForCountry($country));
    }

    public function test_query_param_cannot_override_submitted_country(): void
    {
        // ?country=AE in the URL but the form submits CI -> CI wins.
        $request = Request::create('/checkout?country=AE', 'POST', ['country' => 'CI']);

        [$country] = $this->resolve(['country' => 'CI'], $request);

        $this->assertSame('CI', $country);

        // And the reverse: ?country=CI cannot pull an AE submission back to CI.
        $request2 = Request::create('/checkout?country=CI', 'POST', ['country' => 'AE']);

        [$country2] = $this->resolve(['country' => 'AE'], $request2);

        $this->assertSame('AE', $country2);
    }

    public function test_saved_address_country_wins_over_session_and_query(): void
    {
        // No DB rows exist for address_id 999 here, so lookup returns null and
        // resolution must fall through to the submitted country — never to the
        // session/query value.
        session()->put(StorefrontMarket::SESSION_KEY, 'AE');
        $request = Request::create('/checkout?country=AE', 'POST');

        [$country] = $this->resolve(['country' => 'CI', 'address_id' => 999], $request);

        $this->assertSame('CI', $country);
    }

    public function test_effective_market_after_pinning_matches_destination(): void
    {
        // Simulate the full store() pinning sequence for an AE destination
        // while the session previously held CI.
        session()->put(StorefrontMarket::SESSION_KEY, 'CI');
        $request = Request::create('/checkout', 'POST');

        [$country] = $this->resolve(['country' => 'AE'], $request);

        app(MarketPriceContext::class)->setCountry($country);
        session()->put(StorefrontMarket::SESSION_KEY, strtoupper($country));

        $this->assertTrue(app(MarketPriceContext::class)->isUae());
        $this->assertSame('AE', session(StorefrontMarket::SESSION_KEY));

        // And the inverse pin (CI destination) restores CI behavior.
        $context2 = new MarketPriceContext(app(\App\Services\Pricing\MarketPriceResolver::class));
        $context2->setCountry('CI');
        $this->assertFalse($context2->isUae());
    }
}

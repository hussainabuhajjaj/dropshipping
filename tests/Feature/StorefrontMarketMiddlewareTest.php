<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Http\Middleware\ResolveStorefrontMarket;
use App\Services\Analytics\VisitorLocationResolver;
use App\Services\Pricing\MarketPriceContext;
use Illuminate\Http\Request;
use Tests\TestCase;

class StorefrontMarketMiddlewareTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['markets.uae_enabled' => true]);
    }

    public function test_market_middleware_sets_ae_context_from_explicit_country(): void
    {
        $request = Request::create('/?country=AE');

        $response = app(ResolveStorefrontMarket::class)->handle(
            $request,
            fn (Request $request) => response()->json($request->attributes->get(ResolveStorefrontMarket::REQUEST_ATTRIBUTE))
        );

        $this->assertSame('AE', $response->getData(true)['country']);
        $this->assertSame('uae', app(MarketPriceContext::class)->market());
    }

    public function test_market_middleware_sets_ci_context_from_explicit_country(): void
    {
        $request = Request::create('/?country=CI');

        $response = app(ResolveStorefrontMarket::class)->handle(
            $request,
            fn (Request $request) => response()->json($request->attributes->get(ResolveStorefrontMarket::REQUEST_ATTRIBUTE))
        );

        $this->assertSame('CI', $response->getData(true)['country']);
        $this->assertSame('ci', app(MarketPriceContext::class)->market());
    }

    public function test_unknown_detected_country_remains_unresolved_in_request_state(): void
    {
        $this->app->instance(VisitorLocationResolver::class, new class extends VisitorLocationResolver
        {
            public function resolve(Request $request): array
            {
                return [
                    'country_code' => 'FR',
                    'country_name' => 'France',
                    'region_name' => null,
                    'city_name' => null,
                    'latitude' => null,
                    'longitude' => null,
                ];
            }
        });

        $request = Request::create('/');
        $response = app(ResolveStorefrontMarket::class)->handle(
            $request,
            fn (Request $request) => response()->json($request->attributes->get(ResolveStorefrontMarket::REQUEST_ATTRIBUTE))
        );

        $state = $response->getData(true);
        $this->assertNull($state['country']);
        $this->assertNull($state['market']);
        $this->assertNull($state['currency']);
        $this->assertTrue($state['selection_required']);
        $this->assertNull(app(MarketPriceContext::class)->market());
        $this->assertNull(app(MarketPriceContext::class)->tryPriceForProduct(new \App\Domain\Products\Models\Product));
    }
}

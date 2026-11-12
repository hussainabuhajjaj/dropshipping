<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Mobile\V1;

use App\Http\Controllers\Api\ApiController as BaseApiController;
use App\Services\Currency\MarketMoneyService;
use App\Support\StorefrontMarket;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Http\Resources\Json\ResourceCollection;
use Symfony\Component\HttpFoundation\Response;

class ApiController extends BaseApiController
{
    protected function success(
        mixed $data = null,
        ?string $message = null,
        int $status = Response::HTTP_OK,
        array $meta = [],
        array $links = []
    ): \Illuminate\Http\JsonResponse {
        $state = StorefrontMarket::resolveStorefrontState(request());
        $marketCheckoutEnabled = $state['market'] !== null
            && StorefrontMarket::checkoutEnabledForMarket($state['market']);
        $mobileCheckoutEnabled = $marketCheckoutEnabled
            && $state['market'] === StorefrontMarket::CI;
        $meta['market'] = [
            'id' => $state['market'],
            'country' => $state['country'],
            'currency' => $state['currency'],
            'selection_required' => $state['selection_required'],
            'checkout_enabled' => $mobileCheckoutEnabled,
            'market_checkout_enabled' => $marketCheckoutEnabled,
            'checkout_disabled_reason' => $state['market'] === StorefrontMarket::UAE
                ? 'mobile_payment_provider_not_supported'
                : ($marketCheckoutEnabled ? null : 'market_checkout_disabled'),
        ];

        if ($state['market'] !== null) {
            $money = app(MarketMoneyService::class);
            $meta['market']['currency_metadata'] = $money->metadataForMarket($state['market']);
            $meta['market']['pricing_available'] = $money->tryConvertFromUsd(1.0, $state['market']) !== null;
        } else {
            $meta['market']['pricing_available'] = false;
        }

        if ($data instanceof JsonResource || $data instanceof ResourceCollection) {
            return $data->additional([
                'success' => true,
                'message' => $message,
                'meta' => $meta ?: null,
                'links' => $links ?: null,
            ])->response()->setStatusCode($status);
        }

        return response()->json([
            'success' => true,
            'message' => $message,
            'data' => $data,
            'meta' => $meta ?: null,
            'links' => $links ?: null,
        ], $status);
    }

    // All response helpers now live in App\Http\Controllers\Api\ApiController.
    // This class exists for backward-compatibility with Mobile V1 controllers.
    // Response envelope: { success, message, data, errors, meta, links }
}

<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | Storefront Markets (Phase 1 — minimal)
    |--------------------------------------------------------------------------
    |
    | A market is derived from the shipping destination country only.
    | There is NO IP geolocation and no automatic detection. The default
    | country preserves 100% of existing CI behavior for every visitor who
    | has not explicitly selected another market.
    |
    */

    'default_country' => env('MARKET_DEFAULT_COUNTRY', 'CI'),

    // Controls customer-facing UAE market visibility and access. Checkout has
    // a separate readiness gate below and must remain independently disabled.
    'uae_enabled' => env('MARKET_UAE_ENABLED', false),

    // Checkout remains disabled for UAE until the later checkout/payment phase.
    'checkout_enabled' => [
        'ci' => env('MARKET_CI_CHECKOUT_ENABLED', true),
        'uae' => env('MARKET_CHECKOUT_ENABLED', false),
    ],

    'markets' => [
        'ci' => [
            'label' => 'Côte d’Ivoire',
            'countries' => ['CI'],
            'currency' => 'XOF',
            // CI prices come straight from products.selling_price / variant.price.
            // Those stored prices already embed the CI external_shipping component.
            'prices_from_store' => true,
            // Customer-facing delivery facts. The storefront builds all delivery
            // copy (cart, checkout, confirmation, FAQ, shipping policy) from these.
            // A storefront "delivery_window" site setting still overrides CI.
            'delivery' => [
                'region' => "Côte d'Ivoire",
                'dispatch_window' => env('MARKET_CI_DISPATCH_WINDOW', '24-48 hours'),
                'delivery_window' => env('MARKET_CI_DELIVERY_WINDOW', '7 to 30 business days'),
                'customs' => true,
            ],
        ],
        'uae' => [
            'label' => 'United Arab Emirates',
            'countries' => ['AE'],
            'currency' => 'AED',
            // As printed on the Dubai E-Trader licence; shown in the footer and on the contact page.
            'business' => [
                'name' => ['en' => 'SIMBAZU FOR ONLINE SELLING', 'ar' => 'سيمبازو للبيع عبر الإنترنت'],
                'licence' => '1605161',
            ],
            // UAE prices are computed at runtime from persisted pricing inputs,
            // WITHOUT the CI external_shipping component. Checkout freight is a
            // separate CN -> AE CJ quote (see CJFreightService).
            'prices_from_store' => false,
            // Defaults until an admin edits Market Settings. A locale is only
            // offered once resources/lang/{locale}.json exists. CI has no entry
            // here and keeps its legacy fr/en resolution untouched.
            'locales' => [
                'default' => 'ar',
                'supported' => ['ar', 'en'],
            ],
            // Leave the windows empty until a UAE supplier confirms them: the
            // storefront then says fees and dates are confirmed at checkout
            // instead of promising a time. Set customs to true only if UAE
            // orders ship cross-border and duties can apply.
            'delivery' => [
                'region' => 'the UAE',
                'dispatch_window' => env('MARKET_UAE_DISPATCH_WINDOW'),
                'delivery_window' => env('MARKET_UAE_DELIVERY_WINDOW'),
                'customs' => (bool) env('MARKET_UAE_CUSTOMS_NOTICE', false),
            ],
        ],
    ],
];

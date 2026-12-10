<?php

namespace App\Http\Middleware;

use App\Http\Resources\User\CartResource;
use App\Models\Cart;
use App\Services\User\UserPreferenceService;
use Illuminate\Http\Request;
use Inertia\Middleware;
use App\Http\Controllers\Storefront\Concerns\FormatsCategories;
use App\Models\SiteSetting;
use App\Models\StorefrontSetting;
use App\Services\Promotions\PromotionHomepageService;
use Illuminate\Support\Facades\Schema;
use App\Models\StorefrontBanner;
use App\Domain\Campaigns\Services\LuckyDrawService;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Storage;

class HandleInertiaRequests extends Middleware
{
    use FormatsCategories;

    private UserPreferenceService $preferenceService;

    public function __construct(UserPreferenceService $preferenceService)
    {
        $this->preferenceService = $preferenceService;
    }

    /**
     * The root template that is loaded on the first page visit.
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determine the current asset version.
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        $customer = $request->user('customer');
        $authUser = $customer ?? $request->user();
        $cart = Cart::GetCustomerOrGuestCart();
//        $cart = Cart::query()->where('user_id', auth('web')->id())
//            ->orWhere('session_id', session()->id())
//            ->with('items')
//            ->first();

        $cart_items = isset($cart) ? $cart->items : collect([]);
        $cartModelsById = $cart_items->keyBy('id');
        $cart_quantities = isset($cart) ? $cart->items->sum('quantity') : 0;
        $cart_items = (CartResource::collection($cart_items))->jsonSerialize();
        $marketState = \App\Support\StorefrontMarket::resolveStorefrontState($request);
        $unavailableCartLine = $cart?->items?->first(
            fn (\App\Models\CartItem $item): bool => $item->marketPriceResult()['price'] === null
        );
        $cartSubtotal = ! isset($cart)
            ? 0
            : ($unavailableCartLine === null ? $cart->subTotal() : null);
        $storefrontMarket = $marketState['market'];
        $marketMoney = app(\App\Services\Currency\MarketMoneyService::class);
        $cartCurrency = $storefrontMarket !== null ? $marketMoney->currencyForMarket($storefrontMarket) : null;
        $cart_items = collect($cart_items)->map(function (array $line) use ($marketMoney, $storefrontMarket, $cartCurrency, $cartModelsById): array {
            if ($storefrontMarket === null) {
                $line['price'] = null;
                $line['compare_at_price'] = null;
                $line['currency'] = null;
                return $line;
            }
            $cartItem = $cartModelsById->get($line['id'] ?? null);
            $priceResult = $cartItem?->marketPriceResult();
            $line['price'] = $priceResult !== null
                ? ($priceResult['price'] !== null ? $marketMoney->tryConvertFromUsd($priceResult['price'], $storefrontMarket) : null)
                : $marketMoney->tryConvertFromUsd((float) ($line['price'] ?? 0), $storefrontMarket);
            $line['price_unavailable'] = $line['price'] === null;
            $line['price_unavailable_reason'] = $line['price'] === null
                ? ($priceResult['reason'] ?? 'market_fx_unconfigured')
                : null;
            if (isset($line['compare_at_price'])) {
                $line['compare_at_price'] = $line['price'] !== null
                    ? $marketMoney->tryConvertFromUsd((float) $line['compare_at_price'], $storefrontMarket)
                    : null;
            }
            $line['currency'] = $cartCurrency;
            return $line;
        })->all();
        $cartSubtotal = $storefrontMarket !== null && $cartSubtotal !== null
            ? $marketMoney->tryConvertFromUsd((float) $cartSubtotal, $storefrontMarket)
            : null;
        // Legacy session-cart logic kept for reference only.
        // The canonical cart source is the Cart model + CartResource above.
        // If you reintroduce session carts, update both totals + line serialization.
//        $cart = collect($request->session()->get('cart', []));
//        $cartSubtotal = $cart->reduce(function ($carry, $line) {
//            return $carry + ((float) ($line['price'] ?? 0) * (int) ($line['quantity'] ?? 0));
//        }, 0.0);
        $unreadNotifications = $authUser && method_exists($authUser, 'unreadNotifications')
            ? $authUser->unreadNotifications()->count()
            : 0;
        $site = Schema::hasTable('site_settings')
            ? SiteSetting::query()->first()
            : null;
        $userPreferences = $this->preferenceService->getPreferences();
        $userPreferences['currency'] = $marketState['currency'];
        $marketSettings = app(\App\Services\Markets\MarketSettingsService::class);
        $marketLocale = $marketSettings->resolveLocale($marketState['market'] ?? null, $request);
        // Markets with their own locales (UAE) never inherit the CI language.
        if ($marketLocale !== null) {
            $userPreferences['language'] = $marketLocale;
            $userPreferences['available_languages'] = $marketSettings->supportedLocales((string) $marketState['market']);
        }
        $locale = (string) ($userPreferences['language'] ?? app()->getLocale());
        App::setLocale($locale);
        
        $storefront = Schema::hasTable('storefront_settings')
            ? StorefrontSetting::latestForLocale($locale)
            : null;
        // Contact details shown anywhere on the storefront come from the active
        // market (UAE never shows the CI WhatsApp). Set on this request's copy only.
        $marketContact = $marketSettings->contact($marketState['market'] ?? null, $locale);
        if ($site !== null && ($marketState['market'] ?? null) !== null) {
            $site->support_whatsapp = $marketContact['whatsapp'];
            $site->support_phone = $marketContact['phone'];
            $site->support_email = $marketContact['email'];
            $site->support_hours = $marketContact['hours'];
        }
        $marketSeo = $marketSettings->seo($marketState['market'] ?? null, $locale);

        $translations = [];
        $translationsPath = resource_path("lang/{$locale}.json");
        
        if (is_file($translationsPath)) {
            $decoded = json_decode(file_get_contents($translationsPath), true);
            if (is_array($decoded)) {
                $translations = $decoded;
            }
        }
        $supportChatRealtime = [
            'enabled' => (bool) config('support_chat.realtime.enabled', true),
            'ai_only' => (bool) config('support_chat.ai_only', true),
            'driver' => (string) config('broadcasting.default', 'log'),
            'key' => (string) config('broadcasting.connections.pusher.key', ''),
            'cluster' => (string) config('broadcasting.connections.pusher.options.cluster', ''),
            'ws_host' => trim((string) env('PUSHER_WS_HOST', '')),
            'ws_port' => (int) env('PUSHER_PORT', 443),
            'wss_port' => (int) env('PUSHER_WSS_PORT', 443),
            'force_tls' => (bool) config('broadcasting.connections.pusher.options.useTLS', true),
        ];

        $storefrontRealtime = [
            'enabled' => (string) config('broadcasting.default', 'log') === 'pusher'
                && (string) config('broadcasting.connections.pusher.key', '') !== '',
            'driver' => (string) config('broadcasting.default', 'log'),
            'key' => (string) config('broadcasting.connections.pusher.key', ''),
            'cluster' => (string) config('broadcasting.connections.pusher.options.cluster', ''),
            'ws_host' => trim((string) env('PUSHER_WS_HOST', '')),
            'ws_port' => (int) env('PUSHER_PORT', 443),
            'wss_port' => (int) env('PUSHER_WSS_PORT', 443),
            'force_tls' => (bool) config('broadcasting.connections.pusher.options.useTLS', true),
        ];
//dd(parent::share($request));
        return [
            ...parent::share($request),
            'auth' => [
                'user' => $authUser,
            ],
            'announcement' => $this->storefrontAnnouncement(),
            'flash' => [
                'cart_notice' => $request->session()->get('cart_notice'),
                'review_notice' => $request->session()->get('review_notice'),
                'return_notice' => $request->session()->get('return_notice'),
                'wishlist_notice' => $request->session()->get('wishlist_notice'),
                'contact_notice' => $request->session()->get('contact_notice'),
                'status' => $request->session()->get('status'),
            ],
            'cart' => [
                'lines' => $cart_items,
                'count' => $cart_quantities,
                'subtotal' => $cartSubtotal,
                'currency' => $cartCurrency,
            ],
            'wishlist' => [
                'count' => count($request->session()->get('wishlist', [])),
            ],
            'notifications' => [
                'unreadCount' => $unreadNotifications,
            ],
            'unreadCount' => $unreadNotifications,
            'site' => $site,
            'storefront' => $storefront,
            'appUrl' => rtrim(config('app.url'), '/'),
            'locale' => $locale,
            // Market-aware pricing (Phase 1 — UAE): current storefront market
            // for display purposes only. Checkout always re-derives the market
            // from the authoritative shipping destination country.
            'market' => function () use ($request): array {
                $state = \App\Support\StorefrontMarket::resolveStorefrontState($request);

                return [
                'country' => $state['country'],
                'id' => $state['market'],
                'currency' => $state['currency'],
                'source' => $state['source'],
                'selection_required' => $state['selection_required'],
                'label' => $state['market'] !== null
                    ? (string) config('markets.markets.'.$state['market'].'.label')
                    : null,
                // Delivery facts for the chosen market (config/markets.php); null until a market is chosen.
                'delivery' => $state['market'] !== null
                    ? (array) config('markets.markets.'.$state['market'].'.delivery', [])
                    : null,
                'options' => collect(\App\Support\StorefrontMarket::availableMarketDefinitions())
                    ->map(fn (array $m, string $key) => [
                        'id' => $key,
                        'label' => $m['label'] ?? $key,
                        'country' => $m['countries'][0] ?? strtoupper($key),
                        'currency' => $m['currency'] ?? null,
                    ])
                    ->values()
                    ->all(),
                ];
            },
            'availableLocales' => $marketLocale !== null
                ? collect($userPreferences['available_languages'])
                    ->mapWithKeys(fn (string $code) => [$code => ['ar' => 'العربية', 'en' => 'English', 'fr' => 'Français'][$code] ?? strtoupper($code)])
                    ->all()
                : $this->preferenceService->getAvailableLanguages(),
            'direction' => \App\Services\Markets\MarketSettingsService::isRtl($locale) ? 'rtl' : 'ltr',
            'user_preferences' => $userPreferences,
            'translations' => $translations,
            'supportChatRealtime' => $supportChatRealtime,
            'storefrontRealtime' => $storefrontRealtime,
            'marketContact' => $marketContact,
            'seo' => [
                'title' => $marketSeo['title'] ?? $site?->localizedValue('meta_title', $locale) ?? $site?->meta_title ?? $site?->site_name ?? config('app.name', 'Simbazu'),
                'description' => $marketSeo['description'] ?? $site?->localizedValue('meta_description', $locale) ?? $site?->meta_description ?? $site?->site_description ?? null,
                'image' => $marketSeo['image'] ?? $site?->logo_path ?? null,
            ],
            'categories' => $this->rootCategoriesTree(['children', 'children.children']),
            'homepagePromotions' => app(PromotionHomepageService::class)->getHomepagePromotions(),
            'popupBanners' => $this->popupBanners(),
            'luckyDraw' => $this->activeLuckyDrawSummary(),
        ];
    }

    /**
     * Active lucky-draw campaign summary shared with every storefront page
     * so announcement bars / product badges / cart widgets can link to the
     * real campaign and only render when a draw is live.
     */
    private function activeLuckyDrawSummary(): ?array
    {
        if (! (bool) config('campaigns.lucky_draw.enabled', false)) {
            return null;
        }

        if (! Schema::hasTable('storefront_campaigns')) {
            return null;
        }

        try {
            $campaign = app(LuckyDrawService::class)->activeLuckyDraw(app()->getLocale());

            if (! $campaign) {
                return null;
            }

            $config = $campaign->luckyDrawConfig();
            $minAmount = (float) ($config['min_order_amount'] ?? 0);
            $campaignCurrency = (string) ($config['currency'] ?? 'XOF');

            return [
                'slug' => $campaign->slug,
                'name' => $campaign->localizedValue('name', app()->getLocale()),
                'min_order_amount' => $minAmount,
                // Storefront cart/checkout/product prices are denominated in the
                // base currency (USD), so expose the same threshold in USD for
                // comparisons. Keeps `min_order_amount`/`currency` untouched for
                // display purposes (announcement bar, campaign messaging).
                'min_order_amount_usd' => $this->luckyDrawMinOrderAmountUsd($minAmount, $campaignCurrency),
                'currency' => $campaignCurrency,
                'grand_prize' => (string) ($config['grand_prize'] ?? 'Grand Prize'),
                'accepting_entries' => $campaign->isAcceptingLuckyDrawEntries(),
            ];
        } catch (\Throwable) {
            return null;
        }
    }

    private function luckyDrawMinOrderAmountUsd(float $amount, string $fromCurrency): float
    {
        if ($amount <= 0) {
            return 0.0;
        }

        try {
            return app(\App\Services\Currency\CurrencyConversionService::class)
                ->convertAmount($amount, $fromCurrency, 'USD') ?? 0.0;
        } catch (\Throwable) {
            return $amount;
        }
    }

    private function storefrontAnnouncement(): array
    {
        $cfg = (array) config('app.storefront_announcement', []);

        $enabled = (bool) ($cfg['enabled'] ?? false);
        $message = trim((string) ($cfg['message'] ?? ''));

        // If enabled but message isn't set, don't show a blank bar.
        if (! $enabled || $message === '') {
            return ['enabled' => false];
        }

        return [
            'enabled' => true,
            'message' => $message,
            'level' => (string) ($cfg['level'] ?? 'warning'),
            'dismissible' => (bool) ($cfg['dismissible'] ?? true),
            'id' => $cfg['id'] ?? null,
        ];
    }

    private function popupBanners(): array
    {
        $locale = app()->getLocale();

        $banners = StorefrontBanner::active()
            ->byDisplayType('popup')
            ->with(['product.images', 'category'])
            ->orderBy('display_order')
            ->get();

        return $banners->map(function (StorefrontBanner $banner) use ($locale) {
            return [
                'id' => $banner->id,
                'title' => $banner->localizedValue('title', $locale),
                'description' => $banner->localizedValue('description', $locale),
                'imagePath' => $this->resolveBannerImage($banner),
                'badgeText' => $banner->localizedValue('badge_text', $locale),
                'ctaText' => $banner->localizedValue('cta_text', $locale),
                'ctaUrl' => $banner->getCtaUrl(),
                'ends_at' => $banner->ends_at,
                'promotion' => null,
            ];
        })->values()->all();
    }

    private function resolveBannerImage(StorefrontBanner $banner): ?string
    {
        if ($banner->image_path) {
            return $this->resolveImagePath($banner->image_path);
        }

        if ($banner->target_type === 'product' && $banner->product) {
            $image = $banner->product->images?->first()?->url ?? null;
            return $this->resolveImagePath($image);
        }

        if ($banner->target_type === 'category' && $banner->category) {
            return $this->resolveImagePath($banner->category->hero_image ?? null);
        }

        return null;
    }

    private function resolveImagePath(?string $path): ?string
    {
        // NOTE: Image URL normalization is duplicated in HomeController + API controller.
        // Keep in sync if URL handling changes.
        if (! $path) {
            return null;
        }

        if (str_starts_with($path, 'http://') || str_starts_with($path, 'https://')) {
            return $path;
        }

        return url(Storage::url($path));
    }
}

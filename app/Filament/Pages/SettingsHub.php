<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Filament\Resources\EnvChangeLogResource;
use App\Filament\Resources\FulfillmentProviderResource;
use App\Filament\Resources\HomePageSettingResource;
use App\Filament\Resources\MarketSettingResource;
use App\Filament\Resources\MessageTemplateResource;
use App\Filament\Resources\MetaReplyResource;
use App\Filament\Resources\MobileOnboardingSettingResource;
use App\Filament\Resources\MobileReleaseResource;
use App\Filament\Resources\MobileTranslationResource;
use App\Filament\Resources\NotificationTemplateResource;
use App\Filament\Resources\PaymentResource;
use App\Filament\Resources\ShippingRateResource;
use App\Filament\Resources\ShippingZoneResource;
use App\Filament\Resources\SiteSettingResource;
use App\Filament\Resources\StorefrontSettingResource;
use App\Filament\Resources\UserActivityLogResource;
use App\Filament\Resources\UserResource;
use App\Models\MarketSetting;
use BackedEnum;
use UnitEnum;

/**
 * The one entry point for every admin setting. Each card opens the screen
 * (and tab) that owns the value; settings are not copied here.
 */
class SettingsHub extends BasePage
{
    protected static BackedEnum|string|null $navigationIcon = 'heroicon-o-cog-6-tooth';
    protected static UnitEnum|string|null $navigationGroup = 'Settings';
    protected static ?string $navigationLabel = 'All settings';
    protected static ?int $navigationSort = 1;
    protected static ?string $title = 'Settings';

    protected string $view = 'filament.pages.settings-hub';

    /**
     * @return array<string, array{label: string, icon: string, items: list<array{label: string, description: string, icon: string, url: string, keywords: string}>}>
     */
    public function getSettingsGroups(): array
    {
        $groups = [
            'store' => ['Store', 'heroicon-o-building-storefront', [
                $this->item('Store details', 'Name, logo, contact, theme colours, SEO and languages', 'heroicon-o-information-circle',
                    SiteSettingResource::class, fn () => SiteSettingResource::getUrl('index', ['tab' => 'store']), 'branding logo favicon email phone whatsapp seo locale theme'),
                $this->item('Policies', 'Site-wide refund, shipping, privacy and terms pages (Côte d\'Ivoire)', 'heroicon-o-document-text',
                    SiteSettingResource::class, fn () => SiteSettingResource::getUrl('index', ['tab' => 'policies']), 'legal refund privacy terms cookie customs'),
            ]],
            'markets' => ['Markets', 'heroicon-o-globe-alt', [
                $this->item('Markets', 'Per-market WhatsApp, contacts, languages and SEO (Côte d\'Ivoire, UAE)', 'heroicon-o-globe-alt',
                    MarketSettingResource::class, fn () => MarketSettingResource::getUrl('index'), 'ci uae country whatsapp support phone languages arabic'),
                $this->item('UAE legal pages', 'Shipping, refunds, terms, privacy and cookies for the UAE, in English and Arabic', 'heroicon-o-scale',
                    MarketSettingResource::class, fn () => $this->marketUrl('uae', 'legal'), 'legal policy arabic uae terms privacy refund'),
                $this->item('Exchange rates', 'USD to FCFA, dirham and yuan rates used for prices', 'heroicon-o-banknotes',
                    EnvironmentSettings::class, fn () => EnvironmentSettings::getUrl(), 'currency xof aed usd cny fcfa dirham yuan exchange rate'),
            ]],
            'storefront' => ['Storefront & app', 'heroicon-o-device-phone-mobile', [
                $this->item('Storefront settings', 'Header and footer links, value props, coming-soon mode, newsletter popup', 'heroicon-o-window',
                    StorefrontSettingResource::class, fn () => StorefrontSettingResource::getUrl('index'), 'header footer menu navigation coming soon newsletter'),
                $this->item('Home page', 'Home page sections and hero slides', 'heroicon-o-home',
                    HomePageSettingResource::class, fn () => HomePageSettingResource::getUrl('index'), 'hero banner homepage'),
                $this->item('Hero manager', 'Campaign hero override for the home page', 'heroicon-o-sparkles',
                    HeroManager::class, fn () => HeroManager::getUrl(), 'hero campaign banner'),
                $this->item('App onboarding', 'Mobile app welcome slides', 'heroicon-o-device-phone-mobile',
                    MobileOnboardingSettingResource::class, fn () => MobileOnboardingSettingResource::getUrl('index'), 'mobile app onboarding slides'),
                $this->item('App translations', 'Mobile app text in each language', 'heroicon-o-language',
                    MobileTranslationResource::class, fn () => MobileTranslationResource::getUrl('index'), 'mobile app arabic french translation strings'),
                $this->item('App releases', 'Minimum and latest app versions', 'heroicon-o-arrow-up-circle',
                    MobileReleaseResource::class, fn () => MobileReleaseResource::getUrl('index'), 'mobile app version update force'),
            ]],
            'selling' => ['Selling', 'heroicon-o-shopping-cart', [
                $this->item('Checkout & taxes', 'Tax rate and label, customs, cart minimum and shipping rules', 'heroicon-o-receipt-percent',
                    SiteSettingResource::class, fn () => SiteSettingResource::getUrl('index', ['tab' => 'checkout']), 'tax vat duties minimum cart free shipping threshold'),
                $this->item('Payments', 'Payment history and refunds', 'heroicon-o-credit-card',
                    PaymentResource::class, fn () => PaymentResource::getUrl('index'), 'paystack stripe refund transactions'),
            ]],
            'fulfillment' => ['Fulfillment', 'heroicon-o-truck', [
                $this->item('Shipping zones', 'Where you ship and zone rules', 'heroicon-o-map',
                    ShippingZoneResource::class, fn () => ShippingZoneResource::getUrl('index'), 'shipping delivery zone country'),
                $this->item('Shipping rates', 'Prices per zone and weight', 'heroicon-o-truck',
                    ShippingRateResource::class, fn () => ShippingRateResource::getUrl('index'), 'shipping price rate weight'),
                $this->item('Fulfillment providers', 'Suppliers that fulfil orders, and the default one', 'heroicon-o-building-office',
                    FulfillmentProviderResource::class, fn () => FulfillmentProviderResource::getUrl('index'), 'cj aliexpress supplier provider'),
            ]],
            'communication' => ['Communication', 'heroicon-o-bell', [
                $this->item('Notification templates', 'Order and account emails and SMS', 'heroicon-o-envelope',
                    NotificationTemplateResource::class, fn () => NotificationTemplateResource::getUrl('index'), 'email sms notification template'),
                $this->item('Message templates', 'WhatsApp and messaging templates', 'heroicon-o-chat-bubble-left-right',
                    MessageTemplateResource::class, fn () => MessageTemplateResource::getUrl('index'), 'whatsapp message template'),
                $this->item('Marketing automation', 'Review requests, abandoned carts, cross-sell and win-back', 'heroicon-o-megaphone',
                    SiteSettingResource::class, fn () => SiteSettingResource::getUrl('index', ['tab' => 'marketing']), 'abandoned cart reviews cross-sell win-back email'),
            ]],
            'integrations' => ['Integrations', 'heroicon-o-puzzle-piece', [
                $this->item('CJ Dropshipping', 'CJ account, API access and webhooks', 'heroicon-o-cube',
                    CJIntegration::class, fn () => CJIntegration::getUrl(), 'cj dropshipping api supplier'),
                $this->item('Social sign-in', 'Google and Facebook keys for customer login (admins only)', 'heroicon-o-key',
                    EnvironmentSettings::class, fn () => EnvironmentSettings::getUrl(), 'google facebook apple oauth login social sign in'),
                $this->item('Google Calendar', 'Connection used by the admin calendar', 'heroicon-o-calendar-days',
                    GoogleOAuthSettings::class, fn () => GoogleOAuthSettings::getUrl(), 'google calendar oauth token'),
                $this->item('Meta replies', 'Facebook and Instagram auto-replies', 'heroicon-o-chat-bubble-oval-left',
                    MetaReplyResource::class, fn () => MetaReplyResource::getUrl('index'), 'facebook instagram meta reply'),
            ]],
            'system' => ['System', 'heroicon-o-server-stack', [
                $this->item('Environment', 'Server keys for mail, payments, messaging (admins only)', 'heroicon-o-command-line',
                    EnvironmentSettings::class, fn () => EnvironmentSettings::getUrl(), 'env mail smtp stripe paystack keys secrets'),
                $this->item('Environment changes', 'Who changed which server setting, and when', 'heroicon-o-clock',
                    EnvChangeLogResource::class, fn () => EnvChangeLogResource::getUrl('index'), 'audit env log history'),
                $this->item('Admin users', 'Admin and staff accounts and roles', 'heroicon-o-users',
                    UserResource::class, fn () => UserResource::getUrl('index'), 'admin staff users roles'),
                $this->item('Activity log', 'Changes made in the admin panel', 'heroicon-o-clipboard-document-list',
                    UserActivityLogResource::class, fn () => UserActivityLogResource::getUrl('index'), 'audit activity log'),
            ]],
        ];

        return collect($groups)
            ->map(fn (array $group): array => [
                'label' => $group[0],
                'icon' => $group[1],
                'items' => array_values(array_filter($group[2])),
            ])
            ->filter(fn (array $group): bool => $group['items'] !== [])
            ->all();
    }

    /**
     * A card for a screen, or null when the current admin cannot open it.
     *
     * @param  class-string  $target
     * @return array{label: string, description: string, icon: string, url: string, keywords: string}|null
     */
    private function item(string $label, string $description, string $icon, string $target, \Closure $url, string $keywords = ''): ?array
    {
        $allowed = method_exists($target, 'canViewAny') ? $target::canViewAny() : $target::canAccess();
        $href = $allowed ? $url() : null;

        return $href ? compact('label', 'description', 'icon', 'keywords') + ['url' => $href] : null;
    }

    private function marketUrl(string $market, string $tab): ?string
    {
        $record = MarketSetting::query()->where('market', $market)->first();

        return $record ? MarketSettingResource::getUrl('edit', ['record' => $record, 'tab' => $tab]) : null;
    }
}

<?php

declare(strict_types=1);

namespace App\Filament\Resources;

use App\Filament\Resources\MarketSettingResource\Pages;
use App\Models\MarketSetting;
use BackedEnum;
use Filament\Actions\EditAction;
use Filament\Forms;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Schema;
use Filament\Tables;
use Filament\Tables\Table;

/**
 * Per-market configuration. Hero, navigation, banners, collections, campaigns
 * and promotions are managed in their own resources with a Market field;
 * product availability lives on the product form and product bulk actions.
 */
class MarketSettingResource extends BaseResource
{
    protected static ?string $model = MarketSetting::class;

    protected static BackedEnum|string|null $navigationIcon = 'heroicon-o-globe-europe-africa';
    protected static string|\UnitEnum|null $navigationGroup = 'Settings';
    protected static ?int $navigationSort = 3;
    protected static ?string $navigationLabel = 'Markets';
    protected static bool $adminOnly = true;

    private const LOCALES = ['ar' => 'Arabic (RTL)', 'en' => 'English', 'fr' => 'French'];

    public static function form(Schema $schema): Schema
    {
        return $schema->schema([
            Forms\Components\Placeholder::make('editing_market')
                ->label('You are editing')
                ->content(fn (?MarketSetting $record): string => match ($record?->market) {
                    'ci' => "Côte d'Ivoire (CI · XOF)",
                    'uae' => 'United Arab Emirates (UAE · AED)',
                    default => (string) $record?->market,
                })
                ->columnSpanFull(),
            // ?tab=<key> opens a tab directly; the Settings Hub links rely on these keys.
            Tabs::make('market')->columnSpanFull()->persistTabInQueryString()->tabs([
                Tabs\Tab::make('Localization')->key('localization')->schema([
                    Forms\Components\CheckboxList::make('supported_locales')
                        ->options(self::LOCALES)
                        ->helperText('Leave empty for CI to keep its existing French/English behaviour. A locale is only offered once its translation file exists.'),
                    Forms\Components\Select::make('default_locale')
                        ->options(self::LOCALES)
                        ->helperText('Must be one of the supported languages.')
                        ->in(fn (\Filament\Schemas\Components\Utilities\Get $get): array => $get('supported_locales') ?: array_keys(self::LOCALES)),
                ])->columns(2),
                Tabs\Tab::make('Contact & WhatsApp')->key('contact')->schema([
                    Forms\Components\Placeholder::make('contact_help')
                        ->hiddenLabel()
                        ->columnSpanFull()
                        ->content(fn () => new \Illuminate\Support\HtmlString(
                            'These contacts are shown to shoppers in this market. For Côte d\'Ivoire, an empty field falls back to '
                            .'<a href="'.e(\App\Filament\Resources\SiteSettingResource::getUrl('index', ['tab' => 'store'])).'" style="text-decoration: underline">Store settings → Contact</a>.'
                        )),
                    Forms\Components\TextInput::make('whatsapp_number')
                        ->label('WhatsApp number (international)')
                        ->placeholder('971501234567')
                        ->helperText('Digits with country code, no +. Leave empty to hide WhatsApp buttons in this market (CI falls back to the site setting).')
                        ->regex('/^\+?[0-9 ()\-]{8,20}$/'),
                    Forms\Components\TextInput::make('support_phone')->tel()->maxLength(32),
                    Forms\Components\TextInput::make('support_email')->email(),
                    Forms\Components\TextInput::make('country_name'),
                    Forms\Components\TextInput::make('business_address')->columnSpanFull(),
                    Forms\Components\TextInput::make('maps_url')->label('Google Maps URL')->url()->columnSpanFull(),
                    Forms\Components\KeyValue::make('working_hours')
                        ->keyLabel('Locale (ar, en, fr)')
                        ->valueLabel('Working hours text')
                        ->columnSpanFull(),
                    // Social links were never shown from here; the footer reads Storefront settings.
                    Forms\Components\Placeholder::make('social_help')
                        ->label('Social links')
                        ->columnSpanFull()
                        ->content(fn () => new \Illuminate\Support\HtmlString(
                            'Set in <a href="'.e(\App\Filament\Resources\StorefrontSettingResource::getUrl('index')).'" style="text-decoration: underline">Storefront settings → Social links</a>.'
                        )),
                ])->columns(2),
                Tabs\Tab::make('SEO')->key('seo')->schema([
                    Forms\Components\TextInput::make('seo.en.title')->label('Title (English)'),
                    Forms\Components\Textarea::make('seo.en.description')->label('Description (English)')->rows(2),
                    Forms\Components\TextInput::make('seo.ar.title')->label('Title (Arabic)')->extraInputAttributes(['dir' => 'rtl']),
                    Forms\Components\Textarea::make('seo.ar.description')->label('Description (Arabic)')->rows(2)->extraInputAttributes(['dir' => 'rtl']),
                    Forms\Components\TextInput::make('seo.fr.title')->label('Title (French)'),
                    Forms\Components\Textarea::make('seo.fr.description')->label('Description (French)')->rows(2),
                    Forms\Components\TextInput::make('seo.og_image')->label('Open Graph image URL')->url()->columnSpanFull(),
                ])->columns(2),
                Tabs\Tab::make('Legal pages')->key('legal')->schema(
                    collect(\App\Models\MarketSetting::LEGAL_PAGES)->map(
                        fn (string $label, string $page) => \Filament\Schemas\Components\Section::make($label)
                            ->collapsed()
                            ->schema([
                                Forms\Components\RichEditor::make("legal_pages.{$page}.en")->label('English'),
                                Forms\Components\RichEditor::make("legal_pages.{$page}.ar")->label('Arabic')->extraInputAttributes(['dir' => 'rtl']),
                            ])
                    )->prepend(
                        Forms\Components\Placeholder::make('legal_help')
                            ->hiddenLabel()
                            ->content('Shown on the website and app legal pages for this market. Leave a page empty to use the site-wide text from Site Settings. If the Arabic text is empty, English is shown.')
                    )->values()->all()
                ),
                Tabs\Tab::make('Storefront content')->key('content')->schema([
                    Forms\Components\Placeholder::make('content_help')
                        ->hiddenLabel()
                        ->content('Hero slides (Home Page Settings), header/footer navigation (Storefront Settings), banners, collections, campaigns and promotions each have a Market field. Pick this market there. Product availability is set on each product or with the "Set market availability" bulk action.'),
                ]),
            ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('market')->badge()->formatStateUsing(fn (string $state): string => strtoupper($state)),
                Tables\Columns\TextColumn::make('country_name'),
                Tables\Columns\TextColumn::make('default_locale')->placeholder('legacy'),
                Tables\Columns\TextColumn::make('whatsapp_number')->placeholder('—'),
                Tables\Columns\TextColumn::make('updated_at')->dateTime(),
            ])
            ->recordActions([
                EditAction::make(),
            ]);
    }

    public static function canCreate(): bool
    {
        // One row per market, seeded by the migration.
        return false;
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListMarketSettings::route('/'),
            'edit' => Pages\EditMarketSetting::route('/{record}/edit'),
        ];
    }
}

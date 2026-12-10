<?php

declare(strict_types=1);

namespace App\Filament\Resources;

use App\Filament\Resources\StorefrontCollectionResource\Pages;
use App\Models\Category;
use App\Models\StorefrontCollection;
use BackedEnum;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Forms;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Tables;

use Filament\Tables\Table;
use Illuminate\Support\Str;

class StorefrontCollectionResource extends BaseResource
{
    protected static ?string $model = StorefrontCollection::class;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-rectangle-stack';
    protected static string|\UnitEnum|null $navigationGroup = 'Storefront';
    protected static ?int $navigationSort = 30;

    public static function form(Schema $schema): Schema
    {
        return $schema->columns(12)->schema([
            Section::make('Market')
                ->description('Storefront content is only shown in the selected market.')
                ->schema([
                    \Filament\Forms\Components\Select::make('market')
                        ->options(\App\Models\StorefrontCollection::marketOptions())
                        ->default('ci')
                        ->required()
                        ->native(false),
                ]),
            Section::make('Basics')
                ->description('General collection metadata and visibility options.')
                ->columns(2)
                ->columnSpan(6)
                ->schema([
                    Forms\Components\TextInput::make('title')
                        ->required()
                        ->maxLength(160),
                    Forms\Components\TextInput::make('slug')
                        ->required()
                        ->maxLength(160),
                    Forms\Components\Select::make('type')
                        ->options([
                            'collection' => 'Collection',
                            'guide' => 'Buying Guide',
                            'seasonal' => 'Seasonal Drop',
                            'drop' => 'Drop',
                            'campaign' => 'Campaign',
                        ])
                        ->required(),
                    Forms\Components\Textarea::make('description')
                        ->rows(3),
                    Forms\Components\TextInput::make('display_order')
                        ->numeric()
                        ->default(0),
                    Forms\Components\Toggle::make('is_active')
                        ->default(true),
                ]),

            Section::make('Hero')
                ->description('Configure the hero section that appears above the collection content.')
                ->columns(2)
                ->columnSpan(6)
                ->schema([
                    Forms\Components\TextInput::make('hero_kicker')
                        ->maxLength(120),
                    Forms\Components\Textarea::make('hero_subtitle')
                        ->rows(2),
                    Forms\Components\FileUpload::make('hero_image')
                        ->label('Hero image')
                        ->disk('public')
                        ->directory('collections')
                        ->image()
                        ->imageEditor(),
                    Forms\Components\TextInput::make('hero_cta_label')
                        ->label('CTA label'),
                    Forms\Components\TextInput::make('hero_cta_url')
                        ->label('CTA URL')
                        ->placeholder('/collections/global-home-lab')
                        ->dehydrateStateUsing(fn (?string $state): ?string => self::normalizeRelativeUrl($state)),
                ]),

            Section::make('Content')
                ->description('Rich content and SEO metadata displayed on the landing page.')
                ->columnSpan('full')
                ->schema([
                    Forms\Components\RichEditor::make('content')
                        ->label('Landing page content')
                        ->columnSpan('full'),
                    Grid::make()
                        ->columns(2)
                        ->schema([
                            Forms\Components\TextInput::make('seo_title')
                                ->label('SEO title')
                                ->maxLength(180),
                            Forms\Components\Textarea::make('seo_description')
                                ->label('SEO description')
                                ->rows(2),
                        ]),
                ]),

            Section::make('Schedule & locale')
                ->description('Control when the collection appears and which locales can see it.')
                ->columns(2)
                ->columnSpan(6)
                ->schema([
                    Forms\Components\DateTimePicker::make('starts_at')->native(false),
                    Forms\Components\DateTimePicker::make('ends_at')->native(false),
                    Forms\Components\TextInput::make('timezone')
                        ->placeholder('Africa/Abidjan'),
                    Forms\Components\TagsInput::make('locale_visibility')
                        ->placeholder('en, fr'),
                ]),

            Section::make('Locale overrides')
                ->description('Optional translations and schedule overrides per locale.')
                ->columnSpan('6')
                ->schema([
                    Forms\Components\Repeater::make('locale_overrides')
                        ->columns(2)
                        ->schema([
                            Forms\Components\Select::make('locale')
                                ->options(static::localeOptions())
                                ->required(),
                            Forms\Components\TextInput::make('title')
                                ->maxLength(160),
                            Forms\Components\Textarea::make('description')
                                ->rows(2),
                            Forms\Components\TextInput::make('hero_kicker')
                                ->maxLength(120),
                            Forms\Components\Textarea::make('hero_subtitle')
                                ->rows(2),
                            Forms\Components\TextInput::make('hero_cta_label')
                                ->label('CTA label')
                                ->maxLength(80),
                            Forms\Components\TextInput::make('hero_cta_url')
                                ->label('CTA URL')
                                ->placeholder('/collections/global-home-lab')
                                ->dehydrateStateUsing(fn (?string $state): ?string => self::normalizeRelativeUrl($state)),
                            Forms\Components\RichEditor::make('content')
                                ->label('Landing page content')
                                ->columnSpan('full'),
                            Forms\Components\TextInput::make('seo_title')
                                ->label('SEO title')
                                ->maxLength(180),
                            Forms\Components\Textarea::make('seo_description')
                                ->label('SEO description')
                                ->rows(2),
                            Forms\Components\DateTimePicker::make('starts_at')->native(false),
                            Forms\Components\DateTimePicker::make('ends_at')->native(false),
                            Forms\Components\TextInput::make('timezone')
                                ->placeholder('Africa/Abidjan'),
                        ])
                        ->collapsible(),
                ]),

            Section::make('Product selection')
                ->description('Choose how products are pulled into this collection.')
                ->columnSpan('full')
                ->schema([
                    Grid::make()
                        ->columns(3)
                        ->schema([
                            Forms\Components\Select::make('selection_mode')
                                ->options([
                                    'rules' => 'Rule-based',
                                    'manual' => 'Manual',
                                    'hybrid' => 'Hybrid (Manual + Rules)',
                                ])
                                ->default('rules')
                                ->live()
                                ->required(),
                            Forms\Components\TextInput::make('product_limit')
                                ->numeric()
                                ->minValue(1)
                                ->placeholder('Leave blank for unlimited'),
                            Forms\Components\Select::make('sort_by')
                                ->options([
                                    'newest' => 'Newest',
                                    'price_asc' => 'Price: Low to High',
                                    'price_desc' => 'Price: High to Low',
                                    'rating' => 'Top rated',
                                    'popularity' => 'Most reviewed',
                                    'featured' => 'Featured first',
                                    'random' => 'Random',
                                ])
                                ->placeholder('Default sorting'),
                        ]),

                    Forms\Components\Placeholder::make('manual_products_help')
                        ->label('Manual products')
                        ->content('When Selection Mode is Manual or Hybrid, manage products in the Products tab.')
                        ->visible(fn (Get $get): bool => in_array((string) $get('selection_mode'), ['manual', 'hybrid'], true)),

                    Section::make('Rule-based filters')
                        ->columnSpan('full')
                        ->description('Filter by category, price, stock, and rating when rules are enabled.')
                        ->columns(2)
                        ->schema([
                            Forms\Components\Select::make('category_ids')
                                ->multiple()
                                ->options(fn () => Category::query()->orderBy('name')->pluck('name', 'id'))
                                ->searchable(),
                            Forms\Components\TagsInput::make('category_slugs')
                                ->helperText('Optional: treat these as root category slugs (includes descendants). Example: women, kids, men.')
                                ->placeholder('women, men'),
                            Forms\Components\TagsInput::make('exclude_category_slugs')
                                ->helperText('Optional: exclude these root category slugs (and their descendants).')
                                ->placeholder('kids, baby'),
                            Forms\Components\TextInput::make('min_price')
                                ->numeric()
                                ->label('Min price'),
                            Forms\Components\TextInput::make('max_price')
                                ->numeric()
                                ->label('Max price'),
                            Forms\Components\Toggle::make('in_stock')
                                ->label('In stock only')
                                ->default(true),
                            Forms\Components\Toggle::make('is_featured')
                                ->label('Featured only'),
                            Forms\Components\Select::make('min_rating')
                                ->options([
                                    5 => '5 stars',
                                    4 => '4 stars & up',
                                    3 => '3 stars & up',
                                ]),
                            Forms\Components\TextInput::make('query')
                                ->label('Search keyword'),
                        ])
                        ->visible(fn (Get $get) => in_array($get('selection_mode'), ['rules', 'hybrid'], true)),
                ]),
        ]);
    }

    public static function getRelations(): array
    {
        return [
            StorefrontCollectionResource\RelationManagers\ProductsRelationManager::class,
        ];
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                \Filament\Tables\Columns\TextColumn::make('market')->label('Market')->badge()->formatStateUsing(fn (?string $state): string => strtoupper((string) $state))->sortable(),
                Tables\Columns\TextColumn::make('title')->searchable()->sortable(),
                Tables\Columns\TextColumn::make('type')->badge()->sortable(),
                Tables\Columns\IconColumn::make('is_active')->boolean(),
                Tables\Columns\TextColumn::make('starts_at')->dateTime()->sortable()->toggleable(),
                Tables\Columns\TextColumn::make('ends_at')->dateTime()->sortable()->toggleable(),
                Tables\Columns\TextColumn::make('display_order')->sortable(),
            ])
            ->filters([
                \Filament\Tables\Filters\SelectFilter::make('market')->options(\App\Models\StorefrontCollection::marketOptions()),
            ])
            ->recordActions([
                EditAction::make(),
            ])
            ->toolbarActions([
                DeleteBulkAction::make(),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListStorefrontCollections::route('/'),
            'create' => Pages\CreateStorefrontCollection::route('/create'),
            'edit' => Pages\EditStorefrontCollection::route('/{record}/edit'),
            'pick-products' => Pages\PickProducts::route('/{record}/products/pick'),
        ];
    }

    /**
     * @return array<string, string>
     */
    private static function localeOptions(): array
    {
        return [
            'en' => 'English',
            'fr' => 'Français',
            'ar' => 'العربية',
        ];
    }

    private static function normalizeRelativeUrl(?string $url): ?string
    {
        if (! $url) {
            return null;
        }

        $trimmed = trim($url);
        if ($trimmed === '') {
            return null;
        }

        if (Str::startsWith($trimmed, ['http://', 'https://'])) {
            $relativePath = parse_url($trimmed, PHP_URL_PATH) ?? '';
            $query = parse_url($trimmed, PHP_URL_QUERY);
            $trimmed = $relativePath . ($query ? ('?' . $query) : '');
        }

        return '/' . ltrim($trimmed, '/');
    }
}

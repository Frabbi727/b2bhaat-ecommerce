<?php

declare(strict_types=1);

namespace App\Filament\Seller\Resources\MixMatchOffers;

use App\Enums\MixMatchApprovalStatus;
use App\Filament\Seller\Resources\MixMatchOffers\Pages\CreateMixMatchOffer;
use App\Filament\Seller\Resources\MixMatchOffers\Pages\EditMixMatchOffer;
use App\Filament\Seller\Resources\MixMatchOffers\Pages\ListMixMatchOffers;
use App\Filament\Seller\Resources\MixMatchOffers\Pages\ViewMixMatchOffer;
use App\Models\Category;
use App\Models\MixMatchOffer;
use App\Models\Product;
use App\Services\Formatting\Money;
use App\Services\Promotions\MixMatchOfferService;
use App\Services\Promotions\MixMatchPerformance;
use App\Services\Promotions\MixMatchPricing;
use BackedEnum;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Components\ToggleButtons;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\HtmlString;
use UnitEnum;
use WeakMap;

/**
 * Where a seller creates and manages Mix & Match offers: one page, no wizard. Every save goes through
 * MixMatchOfferService, which holds the rules.
 */
class MixMatchOfferResource extends Resource
{
    protected static ?string $model = MixMatchOffer::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedSquares2x2;

    protected static UnitEnum|string|null $navigationGroup = 'Marketing';

    protected static ?int $navigationSort = 2;

    protected static ?string $modelLabel = 'Mix & Match offer';

    protected static ?string $pluralModelLabel = 'Mix & Match offers';

    protected static ?string $recordTitleAttribute = 'name';

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->where('seller_id', auth()->id());
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('The offer')
                    ->description('Buyers get a bigger discount the more they buy from the products you choose. Our team approves each offer before it starts.')
                    ->schema([
                        TextInput::make('name')
                            ->label('Offer name')
                            ->placeholder('e.g. Buy more shirts, save more')
                            ->required()
                            ->maxLength(120),
                        Textarea::make('description')
                            ->label('Short note (optional)')
                            ->rows(2)
                            ->maxLength(500),
                    ]),

                Section::make('Which products')
                    ->schema([
                        ToggleButtons::make('scope')
                            ->label('The offer covers')
                            ->options([
                                MixMatchOffer::SCOPE_CATEGORY => 'A whole category',
                                MixMatchOffer::SCOPE_PRODUCTS => 'Products I pick',
                            ])
                            ->default(MixMatchOffer::SCOPE_CATEGORY)
                            ->inline()
                            ->live()
                            ->required(),
                        Select::make('category_id')
                            ->label('Category')
                            ->helperText('Your products in this category are included.')
                            ->options(fn (): array => Category::query()->where('is_active', true)->orderBy('name')->pluck('name', 'id')->all())
                            ->searchable()
                            ->live()
                            ->visible(fn (Get $get): bool => $get('scope') === MixMatchOffer::SCOPE_CATEGORY)
                            ->required(fn (Get $get): bool => $get('scope') === MixMatchOffer::SCOPE_CATEGORY),
                        static::productSelect('excluded_product_ids')
                            ->label('Leave out these products (optional)')
                            ->visible(fn (Get $get): bool => $get('scope') === MixMatchOffer::SCOPE_CATEGORY),
                        static::productSelect('included_product_ids')
                            ->label('Products in the offer')
                            ->visible(fn (Get $get): bool => $get('scope') === MixMatchOffer::SCOPE_PRODUCTS)
                            ->required(fn (Get $get): bool => $get('scope') === MixMatchOffer::SCOPE_PRODUCTS),
                    ]),

                Section::make('Discounts')
                    ->description('The discount applies to everything the buyer adds from this offer. Each step needs a higher quantity and a higher percentage.')
                    ->schema([
                        Repeater::make('tiers')
                            ->label('Discount steps')
                            ->schema([
                                TextInput::make('min_quantity')
                                    ->label('When buyer has at least (pcs)')
                                    ->numeric()
                                    ->integer()
                                    ->minValue(1)
                                    ->required()
                                    ->live(onBlur: true),
                                TextInput::make('discount_percent')
                                    ->label('Discount (%)')
                                    ->numeric()
                                    ->minValue(0.01)
                                    ->maxValue(MixMatchOfferService::MAX_PERCENT)
                                    ->suffix('%')
                                    ->required()
                                    ->live(onBlur: true),
                            ])
                            ->columns(2)
                            ->minItems(1)
                            ->defaultItems(1)
                            ->addActionLabel('Add another step')
                            ->reorderable(false)
                            ->live(),
                    ]),

                Section::make('When')
                    ->schema([
                        DateTimePicker::make('starts_at')
                            ->label('Starts')
                            ->seconds(false)
                            ->default(now())
                            ->required(),
                        DateTimePicker::make('ends_at')
                            ->label('Ends (leave empty to run until you stop it)')
                            ->seconds(false)
                            ->after('starts_at'),
                        Toggle::make('is_active')
                            ->label('Offer is on')
                            ->helperText('Switch off to pause the offer at any time.')
                            ->default(true),
                    ])
                    ->columns(2),

                Section::make('Preview')
                    ->schema([
                        Placeholder::make('preview')
                            ->hiddenLabel()
                            ->content(fn (Get $get): HtmlString => static::previewHtml($get)),
                    ]),
            ]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Offer')
                    ->schema([
                        TextEntry::make('name'),
                        TextEntry::make('status')
                            ->badge()
                            ->state(fn (MixMatchOffer $record): string => static::statusLabel($record))
                            ->color(fn (string $state): string => static::statusColor($state)),
                        TextEntry::make('description')->placeholder('-'),
                        TextEntry::make('tiers_summary')
                            ->label('Discount steps')
                            ->state(fn (MixMatchOffer $record): string => static::tiersSummary($record)),
                        TextEntry::make('starts_at')->label('Starts')->dateTime('d M Y, g:i A'),
                        TextEntry::make('ends_at')->label('Ends')->dateTime('d M Y, g:i A')->placeholder('Runs until you stop it'),
                        TextEntry::make('rejection_reason')
                            ->label('Why it was not approved')
                            ->visible(fn (MixMatchOffer $record): bool => $record->approval_status === MixMatchApprovalStatus::Rejected && filled($record->rejection_reason)),
                        TextEntry::make('suspension_reason')
                            ->label('Why it was suspended')
                            ->visible(fn (MixMatchOffer $record): bool => $record->suspended_at !== null && filled($record->suspension_reason)),
                    ])
                    ->columns(2),

                Section::make('How it is doing')
                    ->description('Cancelled orders are not counted.')
                    ->schema([
                        TextEntry::make('orders')
                            ->label('Orders')
                            ->state(fn (MixMatchOffer $record): int => static::performance($record)['orders']),
                        TextEntry::make('units')
                            ->label('Units sold')
                            ->state(fn (MixMatchOffer $record): int => static::performance($record)['units']),
                        TextEntry::make('discount')
                            ->label('Discount given (before returns)')
                            ->state(fn (MixMatchOffer $record): string => Money::taka(static::performance($record)['discount'])),
                        TextEntry::make('net_sales')
                            ->label('Sales (before returns)')
                            ->state(fn (MixMatchOffer $record): string => Money::taka(static::performance($record)['net_sales'])),
                        TextEntry::make('returned_units')
                            ->label('Units returned')
                            ->state(fn (MixMatchOffer $record): int => static::performance($record)['returned_units']),
                    ])
                    ->columns(['default' => 2, 'md' => 5]),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with(['tiers', 'category']))
            ->defaultSort('id', 'desc')
            ->columns([
                TextColumn::make('name')
                    ->label('Offer')
                    ->searchable()
                    ->weight('bold'),
                TextColumn::make('category.name')
                    ->label('Category')
                    ->placeholder('Chosen products')
                    ->visibleFrom('md'),
                TextColumn::make('tiers_summary')
                    ->label('Discount steps')
                    ->state(fn (MixMatchOffer $record): string => static::tiersSummary($record)),
                TextColumn::make('status')
                    ->badge()
                    ->state(fn (MixMatchOffer $record): string => static::statusLabel($record))
                    ->color(fn (string $state): string => static::statusColor($state)),
                TextColumn::make('starts_at')
                    ->label('Starts')
                    ->dateTime('d M Y, g:i A')
                    ->sortable()
                    ->visibleFrom('md'),
                TextColumn::make('ends_at')
                    ->label('Ends')
                    ->dateTime('d M Y, g:i A')
                    ->placeholder('No end date')
                    ->sortable()
                    ->visibleFrom('md'),
            ])
            ->recordActions([
                ViewAction::make(),
                EditAction::make(),
            ]);
    }

    public static function statusLabel(MixMatchOffer $offer): string
    {
        if ($offer->approval_status === MixMatchApprovalStatus::Pending) {
            return 'Pending';
        }

        if ($offer->approval_status === MixMatchApprovalStatus::Rejected) {
            return 'Rejected';
        }

        if ($offer->suspended_at !== null) {
            return 'Suspended';
        }

        if ($offer->ends_at !== null && $offer->ends_at->lte(now())) {
            return 'Ended';
        }

        if (! $offer->is_active) {
            return 'Approved';
        }

        return $offer->starts_at !== null && $offer->starts_at->gt(now()) ? 'Scheduled' : 'Live';
    }

    public static function statusColor(string $label): string
    {
        return match ($label) {
            'Live' => 'success',
            'Pending' => 'warning',
            'Rejected', 'Suspended' => 'danger',
            'Scheduled' => 'info',
            default => 'gray',
        };
    }

    /**
     * Such as "10+ 5% · 20+ 10%".
     */
    public static function tiersSummary(MixMatchOffer $offer): string
    {
        return $offer->tiers
            ->map(fn ($tier): string => (int) $tier->min_quantity.'+ '.static::percent((float) $tier->discount_percent).'%')
            ->implode(' · ');
    }

    /**
     * Turns what the form holds into what MixMatchOfferService::save() expects.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function toServiceData(array $data): array
    {
        $isCategory = ($data['scope'] ?? null) === MixMatchOffer::SCOPE_CATEGORY;

        return [
            'name' => (string) ($data['name'] ?? ''),
            'description' => filled($data['description'] ?? null) ? (string) $data['description'] : null,
            'scope' => $data['scope'] ?? null,
            'category_id' => $isCategory && filled($data['category_id'] ?? null) ? (int) $data['category_id'] : null,
            'product_ids' => array_values(array_map('intval', (array) ($isCategory ? ($data['excluded_product_ids'] ?? []) : ($data['included_product_ids'] ?? [])))),
            'tiers' => array_values(array_map(fn (array $tier): array => [
                'min_quantity' => $tier['min_quantity'] ?? null,
                'discount_percent' => $tier['discount_percent'] ?? null,
            ], array_filter((array) ($data['tiers'] ?? []), 'is_array'))),
            'starts_at' => $data['starts_at'] ?? null,
            'ends_at' => filled($data['ends_at'] ?? null) ? $data['ends_at'] : null,
            'is_active' => (bool) ($data['is_active'] ?? false),
        ];
    }

    /**
     * @return array{orders: int, units: int, discount: float, net_sales: float, returned_units: int}
     */
    protected static function performance(MixMatchOffer $offer): array
    {
        /** @var WeakMap<MixMatchOffer, array{orders: int, units: int, discount: float, net_sales: float, returned_units: int}> $cache */
        static $cache = new WeakMap;

        return $cache[$offer] ??= app(MixMatchPerformance::class)->for($offer);
    }

    protected static function productSelect(string $name): Select
    {
        return Select::make($name)
            ->multiple()
            ->searchable()
            ->getSearchResultsUsing(fn (string $search, Get $get): array => static::ownProducts($get('scope'), $get('category_id'))
                ->whereRaw('LOWER(title) LIKE ?', ['%'.mb_strtolower($search).'%'])
                ->orderBy('title')
                ->limit(50)
                ->pluck('title', 'id')
                ->all())
            ->getOptionLabelsUsing(fn (array $values): array => Product::query()
                ->where('seller_id', auth()->id())
                ->whereIn('id', $values)
                ->pluck('title', 'id')
                ->all());
    }

    /**
     * @return Builder<Product>
     */
    protected static function ownProducts(mixed $scope, mixed $categoryId): Builder
    {
        $query = Product::query()->where('seller_id', auth()->id());

        if ($scope === MixMatchOffer::SCOPE_CATEGORY && filled($categoryId)) {
            $query->where('category_id', (int) $categoryId);
        }

        return $query;
    }

    protected static function previewHtml(Get $get): HtmlString
    {
        $scope = $get('scope');
        $isCategory = $scope === MixMatchOffer::SCOPE_CATEGORY;
        $categoryId = $isCategory && filled($get('category_id')) ? (int) $get('category_id') : null;
        $productIds = array_values(array_map('intval', (array) ($isCategory ? $get('excluded_product_ids') : $get('included_product_ids'))));

        $tiers = collect((array) $get('tiers'))
            ->filter(fn ($tier): bool => is_array($tier) && is_numeric($tier['min_quantity'] ?? null) && is_numeric($tier['discount_percent'] ?? null))
            ->values();

        if (! in_array($scope, [MixMatchOffer::SCOPE_CATEGORY, MixMatchOffer::SCOPE_PRODUCTS], true)
            || ($isCategory && $categoryId === null)
            || (! $isCategory && $productIds === [])
            || $tiers->isEmpty()) {
            return new HtmlString('<span class="text-sm text-gray-500 dark:text-gray-400">Choose the products and add a discount step to see example prices.</span>');
        }

        $products = app(MixMatchOfferService::class)
            ->eligibleProducts((int) auth()->id(), (string) $scope, $categoryId, $productIds)
            ->sellable()
            ->with(['prices.salesChannel', 'retailPrice', 'wholesalePrice'])
            ->orderBy('title')
            ->limit(5)
            ->get();

        if ($products->isEmpty()) {
            return new HtmlString('<span class="text-sm text-danger-600 dark:text-danger-400">None of your products that buyers can currently buy match this yet.</span>');
        }

        $pricing = app(MixMatchPricing::class);
        $rows = $products->map(function (Product $product) use ($tiers, $pricing): string {
            $base = (float) ($product->retailPrice?->unit_price ?? $product->wholesalePrice?->unit_price ?? $product->regular_price ?? 0);
            $steps = $tiers
                ->map(fn (array $tier): string => e((int) $tier['min_quantity'].'+ pcs: '.Money::taka($pricing->discountedPrice($base, (float) $tier['discount_percent']))))
                ->implode(' &middot; ');

            return '<li><span class="font-semibold">'.e($product->title).'</span> ('.e(Money::taka($base)).') &rarr; '.$steps.'</li>';
        })->implode('');

        return new HtmlString('<ul class="space-y-1 text-sm">'.$rows.'</ul><p class="mt-2 text-xs text-gray-500 dark:text-gray-400">Examples use the shop price of the first 5 products.</p>');
    }

    protected static function percent(float $value): string
    {
        return rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.');
    }

    public static function getPages(): array
    {
        return [
            'index' => ListMixMatchOffers::route('/'),
            'create' => CreateMixMatchOffer::route('/create'),
            'view' => ViewMixMatchOffer::route('/{record}'),
            'edit' => EditMixMatchOffer::route('/{record}/edit'),
        ];
    }
}

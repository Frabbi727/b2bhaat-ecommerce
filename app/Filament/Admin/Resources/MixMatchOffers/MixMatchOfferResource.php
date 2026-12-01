<?php

declare(strict_types=1);

namespace App\Filament\Admin\Resources\MixMatchOffers;

use App\Enums\MixMatchApprovalStatus;
use App\Exceptions\MixMatchOfferException;
use App\Filament\Admin\Resources\AuditLogs\AuditLogResource;
use App\Filament\Admin\Resources\MixMatchOffers\Pages\ListMixMatchOffers;
use App\Filament\Admin\Resources\MixMatchOffers\Pages\ViewMixMatchOffer;
use App\Filament\Seller\Resources\MixMatchOffers\MixMatchOfferResource as SellerMixMatchOfferResource;
use App\Models\Category;
use App\Models\MixMatchOffer;
use App\Models\MixMatchOfferProduct;
use App\Models\User;
use App\Services\Formatting\Money;
use App\Services\Promotions\MixMatchOfferService;
use App\Services\Promotions\MixMatchPerformance;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;
use WeakMap;

/**
 * Where admins review sellers' Mix & Match offers and watch how they perform. Read-only apart from the four review
 * actions, which all go through MixMatchOfferService (it holds the rules and refuses decisions made at the wrong time).
 */
class MixMatchOfferResource extends Resource
{
    protected static ?string $model = MixMatchOffer::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedSquares2x2;

    protected static UnitEnum|string|null $navigationGroup = 'Marketing';

    protected static ?int $navigationSort = 4;

    protected static ?string $modelLabel = 'Mix & Match offer';

    protected static ?string $pluralModelLabel = 'Mix & Match offers';

    protected static ?string $recordTitleAttribute = 'name';

    public static function canAccess(): bool
    {
        return auth()->user()?->isCatalogReviewer() === true;
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit(Model $record): bool
    {
        return false;
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function canDeleteAny(): bool
    {
        return false;
    }

    public static function getNavigationBadge(): ?string
    {
        $count = MixMatchOffer::query()->where('approval_status', MixMatchApprovalStatus::Pending->value)->count();

        return $count > 0 ? (string) $count : null;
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
                            ->state(fn (MixMatchOffer $record): string => SellerMixMatchOfferResource::statusLabel($record))
                            ->color(fn (string $state): string => SellerMixMatchOfferResource::statusColor($state)),
                        TextEntry::make('seller_name')
                            ->label('Seller')
                            ->state(fn (MixMatchOffer $record): string => static::sellerName($record)),
                        TextEntry::make('description')->placeholder('-'),
                        TextEntry::make('scope_summary')
                            ->label('Covers')
                            ->state(fn (MixMatchOffer $record): string => static::scopeSummary($record)),
                        TextEntry::make('tiers_summary')
                            ->label('Discount steps')
                            ->state(fn (MixMatchOffer $record): string => SellerMixMatchOfferResource::tiersSummary($record)),
                        TextEntry::make('starts_at')->label('Starts')->dateTime('d M Y, g:i A'),
                        TextEntry::make('ends_at')->label('Ends')->dateTime('d M Y, g:i A')->placeholder('No end date'),
                        TextEntry::make('is_active')
                            ->label('Seller has it switched')
                            ->state(fn (MixMatchOffer $record): string => $record->is_active ? 'On' : 'Off'),
                        TextEntry::make('reviewer')
                            ->label('Reviewed')
                            ->state(fn (MixMatchOffer $record): string => $record->reviewed_at === null
                                ? 'Not yet'
                                : $record->reviewed_at->format('d M Y, g:i A').' by '.(User::query()->whereKey($record->reviewed_by)->value('name') ?? 'an admin'))
                            ->visible(fn (MixMatchOffer $record): bool => $record->reviewed_at !== null),
                        TextEntry::make('rejection_reason')
                            ->label('Why it was not approved')
                            ->visible(fn (MixMatchOffer $record): bool => $record->approval_status === MixMatchApprovalStatus::Rejected && filled($record->rejection_reason)),
                        TextEntry::make('suspension_reason')
                            ->label('Why it was suspended')
                            ->visible(fn (MixMatchOffer $record): bool => $record->suspended_at !== null && filled($record->suspension_reason)),
                    ])
                    ->columns(2),

                Section::make('Eligible products')
                    ->description('The seller\'s products this offer covers right now (first 25).')
                    ->schema([
                        TextEntry::make('eligible_products')
                            ->hiddenLabel()
                            ->state(fn (MixMatchOffer $record): string => static::eligibleProductTitles($record)),
                    ]),

                Section::make('Performance')
                    ->description('Cancelled orders are not counted. A high returned-units figure can mean buyers are gaming the discount.')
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
                            ->state(fn (MixMatchOffer $record): int => static::performance($record)['returned_units'])
                            ->color(fn (MixMatchOffer $record): ?string => static::performance($record)['returned_units'] > 0 ? 'warning' : null),
                    ])
                    ->columns(['default' => 2, 'md' => 5]),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with(['tiers', 'category', 'seller.sellerProfile']))
            ->defaultSort('id', 'desc')
            ->columns([
                TextColumn::make('name')
                    ->label('Offer')
                    ->searchable()
                    ->weight('bold'),
                TextColumn::make('seller_name')
                    ->label('Seller')
                    ->state(fn (MixMatchOffer $record): string => static::sellerName($record)),
                TextColumn::make('category.name')
                    ->label('Category')
                    ->placeholder('Chosen products')
                    ->visibleFrom('md'),
                TextColumn::make('tiers_summary')
                    ->label('Discount steps')
                    ->state(fn (MixMatchOffer $record): string => SellerMixMatchOfferResource::tiersSummary($record)),
                TextColumn::make('status')
                    ->badge()
                    ->state(fn (MixMatchOffer $record): string => SellerMixMatchOfferResource::statusLabel($record))
                    ->color(fn (string $state): string => SellerMixMatchOfferResource::statusColor($state)),
                TextColumn::make('starts_at')
                    ->label('Starts')
                    ->dateTime('d M Y, g:i A')
                    ->sortable()
                    ->visibleFrom('md'),
            ])
            ->filters([
                SelectFilter::make('seller_id')
                    ->label('Seller')
                    ->searchable()
                    ->options(fn (): array => User::query()
                        ->whereIn('id', MixMatchOffer::query()->select('seller_id'))
                        ->orderBy('name')
                        ->pluck('name', 'id')
                        ->all()),
                SelectFilter::make('category_id')
                    ->label('Category')
                    ->options(fn (): array => Category::query()
                        ->whereIn('id', MixMatchOffer::query()->whereNotNull('category_id')->select('category_id'))
                        ->orderBy('name')
                        ->pluck('name', 'id')
                        ->all()),
                SelectFilter::make('status')
                    ->options([
                        'pending' => 'Pending',
                        'rejected' => 'Rejected',
                        'approved' => 'Approved',
                        'live' => 'Live now',
                        'suspended' => 'Suspended',
                    ])
                    ->query(fn (Builder $query, array $data): Builder => match ($data['value'] ?? null) {
                        'pending' => $query->where('approval_status', MixMatchApprovalStatus::Pending->value),
                        'rejected' => $query->where('approval_status', MixMatchApprovalStatus::Rejected->value),
                        'approved' => $query->where('approval_status', MixMatchApprovalStatus::Approved->value),
                        'live' => $query->live(),
                        'suspended' => $query->whereNotNull('suspended_at'),
                        default => $query,
                    }),
            ])
            ->recordActions([
                ...static::reviewActions(),
                Action::make('view')
                    ->label('View')
                    ->icon(Heroicon::OutlinedEye)
                    ->url(fn (MixMatchOffer $record): string => static::getUrl('view', ['record' => $record])),
            ]);
    }

    /**
     * Approve, reject, suspend and unsuspend, each shown only in the state where the service accepts it. Used by both
     * the table and the view page.
     *
     * @return list<Action>
     */
    public static function reviewActions(): array
    {
        return [
            Action::make('approve')
                ->label('Approve')
                ->icon(Heroicon::OutlinedCheckCircle)
                ->color('success')
                ->visible(fn (MixMatchOffer $record): bool => $record->approval_status === MixMatchApprovalStatus::Pending)
                ->requiresConfirmation()
                ->modalHeading('Approve this offer?')
                ->modalDescription('Buyers get the discount as soon as the offer starts, and the seller is told.')
                ->action(fn (MixMatchOffer $record) => static::decide(
                    fn () => app(MixMatchOfferService::class)->approve($record, auth()->user()),
                    'Offer approved',
                )),
            Action::make('reject')
                ->label('Not approve')
                ->icon(Heroicon::OutlinedXCircle)
                ->color('danger')
                ->visible(fn (MixMatchOffer $record): bool => $record->approval_status === MixMatchApprovalStatus::Pending)
                ->modalHeading('Why is this offer not approved?')
                ->schema([
                    Textarea::make('reason')->label('Reason (the seller will see this)')->required()->maxLength(500),
                ])
                ->action(fn (MixMatchOffer $record, array $data) => static::decide(
                    fn () => app(MixMatchOfferService::class)->reject($record, auth()->user(), (string) $data['reason']),
                    'Offer not approved',
                )),
            Action::make('suspend')
                ->label('Suspend')
                ->icon(Heroicon::OutlinedPauseCircle)
                ->color('danger')
                ->visible(fn (MixMatchOffer $record): bool => $record->approval_status === MixMatchApprovalStatus::Approved && $record->suspended_at === null)
                ->modalHeading('Suspend this offer?')
                ->modalDescription('Buyers stop getting the discount straight away.')
                ->schema([
                    Textarea::make('reason')->label('Reason (the seller will see this)')->required()->maxLength(500),
                ])
                ->action(fn (MixMatchOffer $record, array $data) => static::decide(
                    fn () => app(MixMatchOfferService::class)->suspend($record, auth()->user(), (string) $data['reason']),
                    'Offer suspended',
                )),
            Action::make('unsuspend')
                ->label('Unsuspend')
                ->icon(Heroicon::OutlinedPlayCircle)
                ->color('success')
                ->visible(fn (MixMatchOffer $record): bool => $record->suspended_at !== null)
                ->requiresConfirmation()
                ->modalHeading('Unsuspend this offer?')
                ->action(fn (MixMatchOffer $record) => static::decide(
                    fn () => app(MixMatchOfferService::class)->unsuspend($record, auth()->user()),
                    'Offer unsuspended',
                )),
        ];
    }

    /**
     * Audit log page narrowed to this offer's events (record type filter plus the "MixMatchOffer #id" description).
     */
    public static function auditLogUrl(MixMatchOffer $offer): string
    {
        return AuditLogResource::getUrl('index', [
            'tableFilters' => ['auditable_type' => ['value' => MixMatchOffer::class]],
            'tableSearch' => class_basename(MixMatchOffer::class).' #'.$offer->id.' ',
        ]);
    }

    public static function sellerName(MixMatchOffer $offer): string
    {
        return $offer->seller?->sellerProfile?->store_name ?? $offer->seller?->name ?? '-';
    }

    protected static function decide(callable $decision, string $successTitle): void
    {
        try {
            $decision();
        } catch (MixMatchOfferException $e) {
            Notification::make()->title('Could not complete this')->body($e->getMessage())->danger()->send();

            return;
        }

        Notification::make()->title($successTitle)->success()->send();
    }

    protected static function scopeSummary(MixMatchOffer $offer): string
    {
        if ($offer->scope === MixMatchOffer::SCOPE_CATEGORY) {
            $left = $offer->productRules()->where('mode', MixMatchOfferProduct::MODE_EXCLUDE)->count();

            return 'Category: '.($offer->category?->name ?? '-').($left > 0 ? " ({$left} left out)" : '');
        }

        return 'Chosen products';
    }

    protected static function eligibleProductTitles(MixMatchOffer $offer): string
    {
        $query = $offer->eligibleProductQuery();
        $total = (clone $query)->count();

        if ($total === 0) {
            return 'No products match right now.';
        }

        $titles = $query->orderBy('title')->limit(25)->pluck('title')->implode(', ');

        return $total > 25 ? $titles.' and '.($total - 25).' more' : $titles;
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

    public static function getPages(): array
    {
        return [
            'index' => ListMixMatchOffers::route('/'),
            'view' => ViewMixMatchOffer::route('/{record}'),
        ];
    }
}

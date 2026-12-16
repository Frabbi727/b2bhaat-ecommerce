<?php

declare(strict_types=1);

namespace App\Filament\Admin\Resources\SelfDeliveries;

use App\Exceptions\FlashSaleUnavailableException;
use App\Exceptions\InsufficientStockException;
use App\Exceptions\InvalidStatusTransitionException;
use App\Filament\Admin\Resources\SelfDeliveries\Pages\ListSelfDeliveries;
use App\Filament\Admin\Support\ParcelRecallTable;
use App\Filament\Admin\Support\StatusColors;
use App\Models\SubOrder;
use App\Models\User;
use App\Services\Logistics\SelfDeliveryResolutionService;
use BackedEnum;
use Closure;
use DomainException;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

/**
 * Parcels sellers delivered themselves. The admin has the last call on each: decide buyer "I didn't get it" and seller
 * "Buyer refused" requests, close a parcel either way, give it more time, or undo an earlier outcome. Every action goes
 * through SelfDeliveryResolutionService, so commission, stock and refunds follow the normal rules.
 */
class SelfDeliveryResource extends Resource
{
    protected static ?string $model = SubOrder::class;

    protected static ?string $slug = 'self-deliveries';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-hand-raised';

    protected static UnitEnum|string|null $navigationGroup = 'Orders & Fulfilment';

    protected static ?int $navigationSort = 5;

    protected static ?string $navigationLabel = 'Self-deliveries to check';

    protected static ?string $modelLabel = 'self-delivered parcel';

    protected static ?string $pluralModelLabel = 'self-delivered parcels';

    /** Requests waiting longer than this are highlighted. */
    private const STALE_REQUEST_DAYS = 2;

    public static function canAccess(): bool
    {
        $user = auth()->user();

        return $user && in_array($user->role?->slug, ['super_admin', 'admin'], true);
    }

    public static function waitingRequestCount(): int
    {
        return SubOrder::where('is_self_delivered', true)
            ->whereNotNull('delivery_request_type')
            ->whereNull('delivery_request_decision')
            ->whereHas('fulfillmentStatus', fn (Builder $status) => $status->whereIn('slug', SubOrder::OPEN_SELF_DELIVERY_STATUSES))
            ->count();
    }

    public static function getNavigationBadge(): ?string
    {
        $count = self::waitingRequestCount();

        return $count > 0 ? (string) $count : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'warning';
    }

    public static function getNavigationBadgeTooltip(): ?string
    {
        return 'Delivery requests waiting for your decision';
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query
                ->where('is_self_delivered', true)
                ->with(['fulfillmentStatus', 'seller.sellerProfile', 'order.paymentMethod'])
                // Waiting requests first (oldest first), then the longest-open parcels
                ->orderByRaw('CASE WHEN delivery_request_type IS NOT NULL AND delivery_request_decision IS NULL THEN 0 ELSE 1 END')
                ->orderByRaw('COALESCE(delivery_request_at, updated_at) ASC'))
            ->recordClasses(fn (SubOrder $record): ?string => $record->hasWaitingDeliveryRequest()
                && $record->delivery_request_at?->lt(now()->subDays(self::STALE_REQUEST_DAYS)) ? 'bg-warning-50 dark:bg-warning-500/10' : null)
            ->columns([
                TextColumn::make('sub_order_number')->label('Parcel')->searchable()->copyable(),
                TextColumn::make('seller.sellerProfile.store_name')->label('Seller')->searchable(),
                TextColumn::make('order.shipping_address.recipient_phone')->label('Buyer phone')->copyable()->placeholder('—'),
                TextColumn::make('payment_type')->label('Payment')->badge()
                    ->state(fn (SubOrder $record): string => $record->order?->paymentMethod?->slug === 'cod' ? 'COD' : 'Prepaid')
                    ->color(fn (string $state): string => $state === 'COD' ? 'warning' : 'success'),
                TextColumn::make('fulfillmentStatus.name')->label('Status')->badge()
                    ->color(fn (SubOrder $record): string => StatusColors::fulfillment($record->fulfillmentStatus?->slug)),
                ParcelRecallTable::badgeColumn(),
                TextColumn::make('request')->label('Waiting request')->badge()->color('warning')
                    ->state(fn (SubOrder $record): ?string => $record->hasWaitingDeliveryRequest() ? $record->deliveryRequestLabel() : null)
                    ->description(fn (SubOrder $record): ?string => $record->hasWaitingDeliveryRequest()
                        ? trim(($record->delivery_request_note ?? '').' · '.$record->delivery_request_at?->diffForHumans(), ' ·') : null)
                    ->placeholder('—')
                    ->wrap(),
                TextColumn::make('outcome')->label('Outcome')
                    ->state(fn (SubOrder $record): ?string => self::outcomeLabel($record))
                    ->description(fn (SubOrder $record): ?string => $record->delivery_request_decision_note)
                    ->placeholder('—')
                    ->wrap(),
                TextColumn::make('self_delivery_reminded_at')->label('Buyer reminded')->since()->placeholder('—')->toggleable(),
                TextColumn::make('auto_confirm_after')->label('Counts as delivered')->dateTime('d M Y')->placeholder('—')->toggleable(),
                TextColumn::make('created_at')->label('Ordered')->since()->sortable()->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                ParcelRecallTable::filter(),
            ])
            ->recordActions([
                ParcelRecallTable::withdrawAction(),
                Action::make('approveRequest')
                    ->label('Approve')
                    ->button()
                    ->color('warning')
                    ->visible(fn (SubOrder $record): bool => $record->isOpenSelfDelivery() && $record->hasWaitingDeliveryRequest())
                    ->modalHeading('Approve: not delivered')
                    ->modalDescription(fn (SubOrder $record): string => 'The parcel is recorded as returned, the stock goes back and the seller pays no commission.'
                        .($record->order?->paymentMethod?->slug === 'cod' ? ' The buyer paid nothing, so nobody is refunded.' : ' The buyer paid online and is refunded.'))
                    ->schema([self::noteField()])
                    ->action(fn (SubOrder $record, array $data) => self::run(fn (SelfDeliveryResolutionService $service, User $admin) => $service->approveRequest($record, $admin, $data['note']), 'Recorded as returned')),

                Action::make('rejectRequest')
                    ->label('Reject')
                    ->button()
                    ->color('success')
                    ->visible(fn (SubOrder $record): bool => $record->isOpenSelfDelivery() && $record->hasWaitingDeliveryRequest())
                    ->modalHeading('Reject: it was delivered')
                    ->modalDescription('The parcel is recorded as delivered and the seller is charged the commission.')
                    ->schema([self::noteField()])
                    ->action(fn (SubOrder $record, array $data) => self::run(fn (SelfDeliveryResolutionService $service, User $admin) => $service->rejectRequest($record, $admin, $data['note']), 'Recorded as delivered')),

                ActionGroup::make([
                    Action::make('markDelivered')
                        ->label('Mark delivered')
                        ->icon('heroicon-o-check-circle')
                        ->visible(fn (SubOrder $record): bool => $record->isOpenSelfDelivery() && ! $record->hasWaitingDeliveryRequest())
                        ->modalDescription('The parcel is recorded as delivered and the seller is charged the commission.')
                        ->schema([self::noteField()])
                        ->action(fn (SubOrder $record, array $data) => self::run(fn (SelfDeliveryResolutionService $service, User $admin) => $service->markDeliveredByAdmin($record, $admin, $data['note']), 'Recorded as delivered')),

                    Action::make('markReturned')
                        ->label('Mark returned')
                        ->icon('heroicon-o-arrow-uturn-left')
                        ->visible(fn (SubOrder $record): bool => $record->isOpenSelfDelivery() && ! $record->hasWaitingDeliveryRequest())
                        ->modalDescription('The parcel is recorded as returned, the stock goes back and the seller pays no commission. A cash-on-delivery buyer paid nothing, so nobody is refunded.')
                        ->schema([self::noteField()])
                        ->action(fn (SubOrder $record, array $data) => self::run(fn (SelfDeliveryResolutionService $service, User $admin) => $service->markReturnedByAdmin($record, $admin, $data['note']), 'Recorded as returned')),

                    Action::make('extendDeadline')
                        ->label('Give more time')
                        ->icon('heroicon-o-clock')
                        ->visible(fn (SubOrder $record): bool => $record->isOpenSelfDelivery())
                        ->modalDescription('Moves back the day this parcel counts as delivered if nobody reports a problem.')
                        ->schema([
                            TextInput::make('days')->label('Extra days')->numeric()->integer()->minValue(1)->maxValue(60)->default(3)->required(),
                        ])
                        ->action(fn (SubOrder $record, array $data) => self::run(fn (SelfDeliveryResolutionService $service) => $service->extendDeadline($record, (int) $data['days']), 'Deadline extended')),

                    Action::make('undoDelivered')
                        ->label('Undo: never delivered')
                        ->icon('heroicon-o-arrow-uturn-left')
                        ->color('danger')
                        ->visible(fn (SubOrder $record): bool => SelfDeliveryResolutionService::canUndoDelivered($record))
                        ->modalDescription(fn (SubOrder $record): string => 'For a parcel counted as delivered that never reached the buyer. It is recorded as returned, the commission charge is reversed and the stock goes back.'
                            .($record->order?->paymentMethod?->slug === 'cod' ? ' The buyer paid nothing, so nobody is refunded.' : ' The buyer paid online and is refunded.')
                            .' This is final: it cannot be changed back to delivered. Call the buyer first.')
                        ->schema([self::noteField()])
                        ->action(fn (SubOrder $record, array $data) => self::run(fn (SelfDeliveryResolutionService $service, User $admin) => $service->undoDelivered($record, $admin, $data['note']), 'Delivery undone')),

                    Action::make('reverseToDelivered')
                        ->label('Reverse: it was delivered')
                        ->icon('heroicon-o-arrow-path')
                        ->color('danger')
                        ->visible(fn (SubOrder $record): bool => SelfDeliveryResolutionService::canReverseToDelivered($record))
                        ->modalDescription('For a refusal that turned out false. The parcel is recorded as delivered, its items leave stock again and the seller is charged the commission.')
                        ->schema([self::noteField()])
                        ->action(fn (SubOrder $record, array $data) => self::run(fn (SelfDeliveryResolutionService $service, User $admin) => $service->reverseToDelivered($record, $admin, $data['note']), 'Recorded as delivered')),

                    Action::make('reopenDelivered')
                        ->label('Not delivered yet')
                        ->icon('heroicon-o-arrow-uturn-left')
                        ->color('warning')
                        ->visible(fn (SubOrder $record): bool => $record->fulfillmentStatus?->slug === 'delivered')
                        ->disabled(fn (SubOrder $record): bool => SelfDeliveryResolutionService::reopenDeliveredBlockReason($record) !== null)
                        ->tooltip(fn (SubOrder $record): ?string => SelfDeliveryResolutionService::reopenDeliveredBlockReason($record))
                        ->modalDescription('For a parcel closed as delivered by mistake. It goes back to out for delivery with a fresh deadline. No money moves, so the commission already charged stays as it is.')
                        ->schema([self::noteField(255)])
                        ->action(fn (SubOrder $record, array $data) => self::run(fn (SelfDeliveryResolutionService $service, User $admin) => $service->reopenDelivered($record, $admin, $data['note']), 'Parcel reopened')),

                    Action::make('reopenReturned')
                        ->label('Never came back')
                        ->icon('heroicon-o-arrow-uturn-left')
                        ->color('warning')
                        ->visible(fn (SubOrder $record): bool => $record->fulfillmentStatus?->slug === 'returned')
                        ->disabled(fn (SubOrder $record): bool => SelfDeliveryResolutionService::reopenReturnedBlockReason($record) !== null)
                        ->tooltip(fn (SubOrder $record): ?string => SelfDeliveryResolutionService::reopenReturnedBlockReason($record))
                        ->modalDescription('For a parcel recorded as returned that never came back. It goes back to out for delivery with a fresh deadline and its stock is taken out again. No money moves.')
                        ->schema([self::noteField(255)])
                        ->action(fn (SubOrder $record, array $data) => self::run(fn (SelfDeliveryResolutionService $service, User $admin) => $service->reopenReturned($record, $admin, $data['note']), 'Parcel reopened')),
                ])->label('More')->button()->color('gray'),
            ])
            ->emptyStateIcon(Heroicon::OutlinedHandRaised)
            ->emptyStateHeading('Nothing to check')
            ->emptyStateDescription('Parcels sellers deliver themselves appear here until they are delivered or returned.');
    }

    private static function noteField(int $maxLength = 500): Textarea
    {
        return Textarea::make('note')
            ->label('Your note (kept in the audit log)')
            ->placeholder('e.g. Called the buyer on 15 Dec: says the parcel never came')
            ->required()
            ->minLength(5)
            ->maxLength($maxLength);
    }

    private static function outcomeLabel(SubOrder $record): ?string
    {
        return match (true) {
            $record->delivery_request_decision === SubOrder::DECISION_APPROVED => 'Request approved',
            $record->delivery_request_decision === SubOrder::DECISION_REJECTED => 'Request rejected',
            $record->delivery_request_decision === SubOrder::DECISION_CLOSED_BY_BUYER => 'Buyer confirmed receipt',
            $record->delivery_confirmed_by === SubOrder::CONFIRMED_BY_AUTO => 'Closed automatically',
            $record->delivery_confirmed_by === SubOrder::CONFIRMED_BY_BUYER => 'Buyer confirmed receipt',
            $record->delivery_confirmed_by === SubOrder::CONFIRMED_BY_ADMIN => 'Closed by admin',
            $record->delivery_confirmed_by === SubOrder::CONFIRMED_BY_CODE => 'Delivery code',
            default => null,
        };
    }

    /**
     * @param  Closure(SelfDeliveryResolutionService, User): void  $callback
     */
    private static function run(Closure $callback, string $successTitle): void
    {
        /** @var User $admin */
        $admin = auth()->user();

        try {
            $callback(app(SelfDeliveryResolutionService::class), $admin);
        } catch (DomainException|InvalidStatusTransitionException|InsufficientStockException|FlashSaleUnavailableException $exception) {
            Notification::make()->title('Not possible')->body($exception->getMessage())->danger()->send();

            return;
        }

        Notification::make()->title($successTitle)->success()->send();
    }

    public static function getPages(): array
    {
        return [
            'index' => ListSelfDeliveries::route('/'),
        ];
    }
}

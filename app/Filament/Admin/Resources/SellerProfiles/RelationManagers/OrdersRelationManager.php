<?php

declare(strict_types=1);

namespace App\Filament\Admin\Resources\SellerProfiles\RelationManagers;

use App\Filament\Admin\Resources\Orders\OrderResource;
use App\Filament\Admin\Support\DateRangeFilter;
use App\Filament\Admin\Support\StatusColors;
use App\Models\FulfillmentStatus;
use App\Models\SalesChannel;
use App\Models\SubOrder;
use App\Services\Formatting\DisplayDate;
use App\Services\Formatting\Money;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * The seller's parcels (sub-orders) with status, channel and payment filters. The commission shown is what the
 * order expected at checkout; the money actually booked is on the Commission tab.
 */
class OrdersRelationManager extends RelationManager
{
    public const PAYMENT_OPTIONS = [
        'prepaid' => 'Prepaid',
        'courier_cod' => 'Courier COD',
        'self_collected_cod' => 'Self-collected COD',
    ];

    protected static string $relationship = 'subOrders';

    protected static ?string $title = 'Orders';

    /**
     * Sub-order policy lets only super admins and sellers list sub-orders; this tab is for both admin roles.
     */
    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return in_array(auth()->user()?->role?->slug, ['super_admin', 'admin'], true);
    }

    public function isReadOnly(): bool
    {
        return true;
    }

    public static function orderUrl(SubOrder $record): string
    {
        return OrderResource::getUrl('view', ['record' => $record->parent_order_id]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('sub_order_number')
            ->modifyQueryUsing(fn (Builder $query): Builder => $query
                ->with(['fulfillmentStatus:id,name,slug', 'order:id,payment_method_id', 'order.paymentMethod:id,name,slug'])
                ->withExists([
                    'items as has_retail_lines' => fn (Builder $items): Builder => $items->whereIn('order_items.sales_channel_id', self::channelIds(SalesChannel::RETAIL)),
                    'items as has_wholesale_lines' => fn (Builder $items): Builder => $items->whereIn('order_items.sales_channel_id', self::channelIds(SalesChannel::WHOLESALE)),
                ]))
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('sub_order_number')
                    ->label('Number')
                    ->weight('medium')
                    ->searchable(),
                TextColumn::make('created_at')
                    ->label('Date')
                    ->formatStateUsing(fn (SubOrder $record): string => DisplayDate::at($record->created_at))
                    ->sortable(),
                TextColumn::make('fulfillmentStatus.name')
                    ->label('Status')
                    ->badge()
                    ->color(fn (SubOrder $record): string => StatusColors::fulfillment($record->fulfillmentStatus?->slug)),
                TextColumn::make('channel')
                    ->label('Channel')
                    ->badge()
                    ->state(fn (SubOrder $record): string => self::channelOf($record))
                    ->color(fn (string $state): string => match ($state) {
                        'Wholesale' => 'info',
                        'Both' => 'warning',
                        default => 'gray',
                    }),
                TextColumn::make('payment')
                    ->label('Payment')
                    ->state(fn (SubOrder $record): string => self::paymentOf($record)),
                TextColumn::make('subtotal')
                    ->label('Amount')
                    ->formatStateUsing(fn ($state): string => Money::taka($state))
                    ->alignEnd()
                    ->sortable(),
                TextColumn::make('commission_amount')
                    ->label('Commission (expected)')
                    ->formatStateUsing(fn ($state): string => Money::taka($state))
                    ->alignEnd(),
            ])
            ->filters([
                DateRangeFilter::make('created_at'),
                SelectFilter::make('fulfillment_status_id')
                    ->label('Status')
                    ->options(fn (): array => FulfillmentStatus::query()->orderBy('sort_order')->pluck('name', 'id')->all()),
                SelectFilter::make('channel')
                    ->label('Channel')
                    ->options([SalesChannel::RETAIL => 'Retail', SalesChannel::WHOLESALE => 'Wholesale'])
                    ->query(fn (Builder $query, array $data): Builder => in_array($data['value'] ?? null, [SalesChannel::RETAIL, SalesChannel::WHOLESALE], true)
                        ? $query->whereHas('items', fn (Builder $items): Builder => $items->whereIn('order_items.sales_channel_id', self::channelIds($data['value'])))
                        : $query),
                SelectFilter::make('payment')
                    ->label('Payment')
                    ->options(self::PAYMENT_OPTIONS)
                    ->query(fn (Builder $query, array $data): Builder => self::wherePayment($query, $data['value'] ?? null)),
            ])
            ->filtersFormColumns(2)
            ->recordUrl(fn (SubOrder $record): string => self::orderUrl($record));
    }

    private static function wherePayment(Builder $query, mixed $payment): Builder
    {
        $cod = fn (Builder $method): Builder => $method->where('slug', 'cod');

        return match ($payment) {
            'prepaid' => $query->whereDoesntHave('order.paymentMethod', $cod),
            'courier_cod' => $query->whereHas('order.paymentMethod', $cod)->where('sub_orders.is_self_delivered', false),
            'self_collected_cod' => $query->whereHas('order.paymentMethod', $cod)->where('sub_orders.is_self_delivered', true),
            default => $query,
        };
    }

    private static function paymentOf(SubOrder $record): string
    {
        if ($record->order?->paymentMethod?->slug !== 'cod') {
            return self::PAYMENT_OPTIONS['prepaid'];
        }

        return $record->is_self_delivered === true ? self::PAYMENT_OPTIONS['self_collected_cod'] : self::PAYMENT_OPTIONS['courier_cod'];
    }

    private static function channelOf(SubOrder $record): string
    {
        return match (true) {
            $record->has_retail_lines && $record->has_wholesale_lines => 'Both',
            (bool) $record->has_wholesale_lines => 'Wholesale',
            default => 'Retail',
        };
    }

    /**
     * @return list<int>
     */
    private static function channelIds(string $slug): array
    {
        $ids = once(fn (): array => SalesChannel::query()->pluck('id', 'slug')->map(fn ($id): int => (int) $id)->all());

        return isset($ids[$slug]) ? [$ids[$slug]] : [];
    }
}

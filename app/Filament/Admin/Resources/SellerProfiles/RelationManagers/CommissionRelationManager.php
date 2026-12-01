<?php

declare(strict_types=1);

namespace App\Filament\Admin\Resources\SellerProfiles\RelationManagers;

use App\Filament\Admin\Resources\AccountingJournalEntries\AccountingJournalEntryResource;
use App\Filament\Admin\Support\DateRangeFilter;
use App\Models\Accounting\AccountingJournalEntry;
use App\Models\SellerProfile;
use App\Services\Accounting\SellerMoneyService;
use App\Services\Formatting\DisplayDate;
use App\Services\Formatting\Money;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Commission the journal booked for the seller: one row per journal entry on commission revenue, dated by that
 * entry, so a refund shows as its own negative row and the total for a range equals the journal.
 *
 * Rows are the grouped journal query wrapped as a sub-select named like the journal entries table, so Filament
 * pages, sorts and filters it as plain rows keyed by entry id.
 *
 * Received or owed: commission cut from a payout is received. Commission charged to the balance of a seller who
 * kept the cash is shown "Owed (while balance below zero)" on every such row while their balance is below zero,
 * and received once it is not. That is a seller-level state, so the owed rows can add up to more than the balance
 * below zero; the decision panel carries the exact amount owed.
 */
class CommissionRelationManager extends RelationManager
{
    public const HOW_COLLECTED = [
        'payout' => 'Cut from their payout',
        'balance' => 'Charged to their balance (they kept the cash)',
    ];

    public const RECEIVED = 'Received';

    public const OWED = 'Owed (while balance below zero)';

    protected static string $relationship = 'subOrders';

    protected static ?string $title = 'Commission';

    protected ?bool $sellerOwesFromBalance = null;

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return in_array(auth()->user()?->role?->slug, ['super_admin', 'admin'], true);
    }

    public function isReadOnly(): bool
    {
        return true;
    }

    public static function entryUrl(int $entryId): string
    {
        return AccountingJournalEntryResource::getUrl('view', ['record' => $entryId]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn (): Builder => $this->commissionRows())
            ->modelLabel('commission entry')
            ->pluralModelLabel('commission entries')
            ->defaultSort(fn (Builder $query): Builder => $query->orderByDesc('entry_date')->orderByDesc('id'))
            ->columns([
                TextColumn::make('entry_date')
                    ->label('Date')
                    ->formatStateUsing(fn (AccountingJournalEntry $record): string => DisplayDate::at($record->entry_date, withTime: false))
                    ->sortable(),
                TextColumn::make('sub_order_number')
                    ->label('Sub-order')
                    ->placeholder('—'),
                TextColumn::make('financial_event')
                    ->label('What happened')
                    ->formatStateUsing(fn (?string $state): string => SellerMoneyService::eventLabel((string) $state))
                    ->wrap(),
                TextColumn::make('how_collected')
                    ->label('How we get it')
                    ->state(fn (AccountingJournalEntry $record): string => (bool) $record->getAttribute('is_self_delivered')
                        ? self::HOW_COLLECTED['balance']
                        : self::HOW_COLLECTED['payout'])
                    ->wrap(),
                TextColumn::make('amount')
                    ->label('Amount')
                    ->formatStateUsing(fn ($state): string => Money::taka($state))
                    ->color(fn ($state): ?string => (float) $state < 0 ? 'danger' : null)
                    ->alignEnd(),
                TextColumn::make('collection_status')
                    ->label('Received or owed')
                    ->badge()
                    ->state(fn (AccountingJournalEntry $record): string => (bool) $record->getAttribute('is_self_delivered') && $this->sellerOwesFromBalance()
                        ? self::OWED
                        : self::RECEIVED)
                    ->color(fn (string $state): string => $state === self::OWED ? 'warning' : 'success'),
            ])
            ->filters([
                DateRangeFilter::make('entry_date'),
                SelectFilter::make('how_collected')
                    ->label('How we get it')
                    ->options(self::HOW_COLLECTED)
                    ->query(fn (Builder $query, array $data): Builder => match ($data['value'] ?? null) {
                        'balance' => $this->whereSelfDelivered($query, true),
                        'payout' => $this->whereSelfDelivered($query, false),
                        default => $query,
                    }),
                SelectFilter::make('collection_status')
                    ->label('Received or owed')
                    ->options(['received' => self::RECEIVED, 'owed' => 'Owed'])
                    ->query(fn (Builder $query, array $data): Builder => match ($data['value'] ?? null) {
                        'owed' => $this->sellerOwesFromBalance() ? $this->whereSelfDelivered($query, true) : $query->whereRaw('1 = 0'),
                        'received' => $this->sellerOwesFromBalance() ? $this->whereSelfDelivered($query, false) : $query,
                        default => $query,
                    }),
            ])
            ->filtersFormColumns(2)
            ->contentFooter(fn (): View => $this->footer())
            ->recordUrl(fn (AccountingJournalEntry $record): string => self::entryUrl((int) $record->getKey()));
    }

    /**
     * @return Builder<AccountingJournalEntry>
     */
    private function commissionRows(): Builder
    {
        $lines = app(SellerMoneyService::class)->commissionLinesQuery($this->sellerId());

        $rows = DB::query()
            ->fromSub($lines, 'commission_lines')
            ->leftJoin('sub_orders as line_sub_orders', 'line_sub_orders.id', '=', 'commission_lines.sub_order_id')
            ->select('commission_lines.*', 'commission_lines.entry_id as id', 'line_sub_orders.is_self_delivered');

        $entries = new AccountingJournalEntry;

        return $entries->newQuery()->fromSub($rows, $entries->getTable());
    }

    private function whereSelfDelivered(Builder $query, bool $selfDelivered): Builder
    {
        $column = $query->qualifyColumn('is_self_delivered');

        return $selfDelivered
            ? $query->where($column, true)
            : $query->where(fn (Builder $inner): Builder => $inner->whereNull($column)->orWhere($column, false));
    }

    /**
     * The journal's net commission for the picked dates, whatever the other filters show.
     */
    private function footer(): View
    {
        [$from, $to] = DateRangeFilter::resolve($this->getTableFilterState(DateRangeFilter::NAME));
        $net = app(SellerMoneyService::class)->periodFigures($this->sellerId(), $from, $to)['commission_net'];

        return view('filament.admin.resources.seller-profiles._commission-footer', [
            'label' => 'Net commission in range ('.DateRangeFilter::label($from, $to).', all rows)',
            'amount' => Money::taka($net),
        ]);
    }

    private function sellerOwesFromBalance(): bool
    {
        return $this->sellerOwesFromBalance ??= app(SellerMoneyService::class)->summary($this->sellerId())['they_owe_us']['from_balance'] > 0;
    }

    private function sellerId(): int
    {
        /** @var SellerProfile $profile */
        $profile = $this->getOwnerRecord();

        return (int) $profile->user_id;
    }
}

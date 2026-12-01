<?php

declare(strict_types=1);

namespace App\Filament\Admin\Resources\SellerProfiles\RelationManagers;

use App\Enums\Accounting\AccountingEvent;
use App\Filament\Admin\Resources\SellerProfiles\RelationManagers\Concerns\IsSellerDetailsTab;
use App\Filament\Admin\Support\DateRangeFilter;
use App\Filament\Admin\Support\SellerDecisionActions;
use App\Models\Accounting\AccountingJournalEntry;
use App\Models\WalletTransaction;
use App\Services\Formatting\DisplayDate;
use App\Services\Formatting\Money;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * The seller's withdrawal requests and what became of them. Channel and TrxID come from the journal entry that
 * recorded the payment; pending rows can be paid or rejected here with the same actions as the payouts list.
 */
class PayoutsRelationManager extends RelationManager
{
    use IsSellerDetailsTab;

    public const STATUS_OPTIONS = [
        WalletTransaction::STATUS_REQUESTED => 'Waiting to be paid',
        WalletTransaction::STATUS_DISBURSED => 'Paid',
        WalletTransaction::STATUS_REJECTED => 'Rejected',
    ];

    public const CHANNEL_LABELS = [
        'bank' => 'Bank transfer',
        'bkash' => 'bKash',
        'nagad' => 'Nagad',
    ];

    protected static string $relationship = 'walletTransactions';

    protected static ?string $title = 'Payouts';

    public function isReadOnly(): bool
    {
        return true;
    }

    public function table(Table $table): Table
    {
        return $table
            ->modelLabel('payout')
            ->pluralModelLabel('payouts')
            ->modifyQueryUsing(fn (Builder $query): Builder => $query
                ->select('wallet_transactions.*')
                ->where('wallet_transactions.transaction_type', WalletTransaction::TYPE_PAYOUT)
                ->addSelect([
                    'paid_channel' => self::disbursementEntry()->select('metadata->channel'),
                    'paid_trx_id' => self::disbursementEntry()->select('metadata->trx_id'),
                ]))
            ->defaultSort(fn (Builder $query): Builder => $query->orderByDesc('wallet_transactions.created_at')->orderByDesc('wallet_transactions.id'))
            ->columns([
                TextColumn::make('amount')
                    ->label('Amount')
                    ->formatStateUsing(fn ($state): string => Money::taka(abs((float) $state)))
                    ->weight('medium')
                    ->alignEnd(),
                TextColumn::make('created_at')
                    ->label('Requested')
                    ->formatStateUsing(fn (WalletTransaction $record): string => DisplayDate::at($record->created_at))
                    ->sortable(),
                TextColumn::make('status')
                    ->label('Status')
                    ->badge()
                    ->formatStateUsing(fn (?string $state): string => self::STATUS_OPTIONS[$state] ?? (string) $state)
                    ->color(fn (?string $state): string => match ($state) {
                        WalletTransaction::STATUS_REQUESTED => 'warning',
                        WalletTransaction::STATUS_DISBURSED => 'success',
                        WalletTransaction::STATUS_REJECTED => 'danger',
                        default => 'gray',
                    }),
                TextColumn::make('paid_on')
                    ->label('Paid')
                    ->state(fn (WalletTransaction $record): ?string => $record->status === WalletTransaction::STATUS_DISBURSED
                        ? DisplayDate::at($record->updated_at, withTime: false)
                        : null)
                    ->placeholder('—'),
                TextColumn::make('channel')
                    ->label('Channel')
                    ->state(fn (WalletTransaction $record): ?string => filled($record->getAttribute('paid_channel'))
                        ? (self::CHANNEL_LABELS[$record->getAttribute('paid_channel')] ?? (string) $record->getAttribute('paid_channel'))
                        : null)
                    ->placeholder('—'),
                TextColumn::make('trx_id')
                    ->label('TrxID')
                    ->state(fn (WalletTransaction $record): ?string => self::trxIdOf($record))
                    ->fontFamily('mono')
                    ->copyable()
                    ->placeholder('—'),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->label('Status')
                    ->options(self::STATUS_OPTIONS)
                    ->query(fn (Builder $query, array $data): Builder => array_key_exists((string) ($data['value'] ?? ''), self::STATUS_OPTIONS)
                        ? $query->where('wallet_transactions.status', $data['value'])
                        : $query),
                DateRangeFilter::make('created_at'),
            ])
            ->filtersFormColumns(2)
            ->recordActions([
                SellerDecisionActions::payOutTransaction()->after(fn () => $this->announceSellerDetailsUpdated()),
                SellerDecisionActions::rejectPayoutTransaction()->after(fn () => $this->announceSellerDetailsUpdated()),
            ]);
    }

    /**
     * The journal entry that recorded paying this payout out, as a correlated sub-query.
     *
     * @return Builder<AccountingJournalEntry>
     */
    private static function disbursementEntry(): Builder
    {
        return AccountingJournalEntry::query()
            ->whereColumn('accounting_journal_entries.reference_id', 'wallet_transactions.id')
            ->where('accounting_journal_entries.reference_type', WalletTransaction::class)
            ->where('accounting_journal_entries.financial_event', AccountingEvent::PAYOUT_DISBURSED->value)
            ->latest('accounting_journal_entries.id')
            ->limit(1);
    }

    /**
     * Older payouts have no TrxID in the journal metadata; their reference note carries it.
     */
    private static function trxIdOf(WalletTransaction $record): ?string
    {
        if (filled($record->getAttribute('paid_trx_id'))) {
            return (string) $record->getAttribute('paid_trx_id');
        }

        if (preg_match('/TrxID: ([^\]]+)\]/', (string) $record->reference_note, $matches) === 1) {
            return trim($matches[1]);
        }

        return null;
    }
}

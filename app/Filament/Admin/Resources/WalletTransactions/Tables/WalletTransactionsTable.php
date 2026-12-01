<?php

declare(strict_types=1);

namespace App\Filament\Admin\Resources\WalletTransactions\Tables;

use App\Filament\Admin\Support\SellerDecisionActions;
use App\Models\WalletTransaction;
use App\Services\Formatting\Money;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;

class WalletTransactionsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('wallet.seller.sellerProfile.store_name')
                    ->label('Seller')
                    ->description(fn (WalletTransaction $record): ?string => $record->wallet?->seller?->phone)
                    ->weight('medium')
                    ->searchable(),

                TextColumn::make('transaction_type')
                    ->label('Entry')
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => self::typeLabels()[$state] ?? str($state)->headline()->toString())
                    ->color(fn (string $state): string => match ($state) {
                        'payout' => 'info',
                        'escrow_release' => 'success',
                        'escrow_hold', 'escrow_hold_adjustment' => 'warning',
                        'payout_reversal', 'return_reversal', 'escrow_refund' => 'danger',
                        default => 'gray',
                    }),

                TextColumn::make('amount')
                    ->formatStateUsing(fn ($state): string => Money::taka($state))
                    ->weight('semibold')
                    ->sortable(),

                TextColumn::make('status')
                    ->label('Payout status')
                    ->badge()
                    ->placeholder('—')
                    ->formatStateUsing(fn (?string $state): ?string => match ($state) {
                        WalletTransaction::STATUS_REQUESTED => 'Waiting to be paid',
                        WalletTransaction::STATUS_DISBURSED => 'Paid',
                        WalletTransaction::STATUS_REJECTED => 'Rejected',
                        default => $state,
                    })
                    ->color(fn (?string $state): string => match ($state) {
                        WalletTransaction::STATUS_REQUESTED => 'warning',
                        WalletTransaction::STATUS_DISBURSED => 'success',
                        WalletTransaction::STATUS_REJECTED => 'danger',
                        default => 'gray',
                    }),

                TextColumn::make('reference_note')
                    ->label('Details')
                    ->limit(70)
                    ->tooltip(fn (WalletTransaction $record): ?string => $record->reference_note)
                    ->wrap()
                    ->searchable()
                    ->visibleFrom('lg'),

                TextColumn::make('created_at')
                    ->label('Date')
                    ->dateTime('d M Y, g:i A')
                    ->sortable(),
            ])
            ->filters([
                SelectFilter::make('transaction_type')
                    ->label('Entry')
                    ->options(self::typeLabels()),
            ])
            ->emptyStateIcon(Heroicon::OutlinedBanknotes)
            ->emptyStateHeading('Nothing here')
            ->emptyStateDescription('Payout requests from sellers appear in “Waiting to be paid”.')
            ->recordActions([
                SellerDecisionActions::payOutTransaction(),
                SellerDecisionActions::rejectPayoutTransaction(),
            ]);
    }

    /**
     * @return array<string, string>
     */
    public static function typeLabels(): array
    {
        return [
            'payout' => 'Payout request',
            'escrow_hold' => 'Held in escrow',
            'escrow_release' => 'Released to seller',
            'escrow_refund' => 'Escrow refunded',
            'escrow_hold_adjustment' => 'Escrow adjustment',
            'return_reversal' => 'Return reversal',
            'payout_reversal' => 'Rejected payout returned',
        ];
    }
}

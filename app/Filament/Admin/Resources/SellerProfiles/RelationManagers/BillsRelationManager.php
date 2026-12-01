<?php

declare(strict_types=1);

namespace App\Filament\Admin\Resources\SellerProfiles\RelationManagers;

use App\Filament\Admin\Resources\SellerProfiles\RelationManagers\Concerns\IsSellerDetailsTab;
use App\Filament\Admin\Support\DateRangeFilter;
use App\Filament\Admin\Support\SellerDecisionActions;
use App\Models\SellerInvoice;
use App\Models\SellerPayment;
use App\Models\SellerProfile;
use App\Models\SellerSubscription;
use App\Services\Formatting\DisplayDate;
use App\Services\Formatting\Money;
use App\Services\Monetization\SellerTermsSummary;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;

/**
 * The seller's plan and every bill we raised for them. An unpaid bill with a payment the seller sent for checking
 * shows as "Waiting for our check"; row actions mark a bill paid or check that payment.
 */
class BillsRelationManager extends RelationManager
{
    use IsSellerDetailsTab;

    public const TYPE_OPTIONS = [
        SellerInvoice::TYPE_SUBSCRIPTION_FEE => 'Plan fee',
        SellerInvoice::TYPE_LISTING_PACK => 'Listing pack',
        SellerInvoice::TYPE_COD_COMMISSION_DEFICIT => 'Commission on cash they collected',
        'other' => 'Other fee',
    ];

    public const STATUS_OPTIONS = [
        'unpaid' => 'Unpaid',
        'waiting_check' => 'Waiting for our check',
        SellerInvoice::STATUS_PAID => 'Paid',
        SellerInvoice::STATUS_VOID => 'Void',
        SellerInvoice::STATUS_REFUNDED => 'Refunded',
    ];

    public const METHOD_LABELS = [
        SellerPayment::METHOD_BKASH => 'bKash',
        SellerPayment::METHOD_NAGAD => 'Nagad',
        SellerPayment::METHOD_BANK_WIRE => 'Bank transfer',
        SellerPayment::METHOD_WALLET_BALANCE => 'From their balance',
        SellerPayment::METHOD_SSLCOMMERZ => 'Card / online',
        SellerPayment::METHOD_ADMIN_WAIVER => 'Waived by admin',
    ];

    protected static string $relationship = 'invoices';

    protected static ?string $title = 'Bills & plan';

    public function isReadOnly(): bool
    {
        return true;
    }

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('invoice_number')
            ->modelLabel('bill')
            ->pluralModelLabel('bills')
            ->header(fn (): View => $this->planHeader())
            ->modifyQueryUsing(fn (Builder $query): Builder => $query
                ->withExists(['payments as has_payment_to_check' => fn (Builder $payments): Builder => $payments->where('status', SellerPayment::STATUS_PENDING_VERIFICATION)])
                ->addSelect(['paid_method' => SellerPayment::query()
                    ->select('payment_method')
                    ->whereColumn('seller_payments.invoice_id', 'seller_invoices.id')
                    ->where('status', SellerPayment::STATUS_SUCCESSFUL)
                    ->latest('id')
                    ->limit(1)]))
            ->defaultSort(fn (Builder $query): Builder => $query->orderByDesc('seller_invoices.created_at')->orderByDesc('seller_invoices.id'))
            ->columns([
                TextColumn::make('invoice_number')
                    ->label('Number')
                    ->weight('medium')
                    ->searchable(),
                TextColumn::make('type')
                    ->label('Type')
                    ->state(fn (SellerInvoice $record): string => self::TYPE_OPTIONS[$record->invoice_type] ?? self::TYPE_OPTIONS['other'])
                    ->wrap(),
                TextColumn::make('total_amount')
                    ->label('Amount')
                    ->formatStateUsing(fn ($state): string => Money::taka($state))
                    ->alignEnd(),
                TextColumn::make('created_at')
                    ->label('Issued')
                    ->formatStateUsing(fn (SellerInvoice $record): string => DisplayDate::at($record->created_at, withTime: false))
                    ->sortable(),
                TextColumn::make('due_date')
                    ->label('Due')
                    ->formatStateUsing(fn (SellerInvoice $record): string => $record->due_date?->format('j M Y') ?? '—')
                    ->placeholder('—'),
                TextColumn::make('bill_status')
                    ->label('Status')
                    ->badge()
                    ->state(fn (SellerInvoice $record): string => self::STATUS_OPTIONS[self::statusOf($record)] ?? (string) $record->status)
                    ->color(fn (SellerInvoice $record): string => match (self::statusOf($record)) {
                        'unpaid' => $record->due_date !== null && $record->due_date->toDateString() < now(DisplayDate::timezone())->toDateString() ? 'danger' : 'warning',
                        'waiting_check' => 'info',
                        SellerInvoice::STATUS_PAID => 'success',
                        default => 'gray',
                    }),
                TextColumn::make('paid_at')
                    ->label('Paid')
                    ->formatStateUsing(fn (SellerInvoice $record): string => DisplayDate::at($record->paid_at, withTime: false))
                    ->placeholder('—'),
                TextColumn::make('method')
                    ->label('Method')
                    ->state(fn (SellerInvoice $record): ?string => $record->getAttribute('paid_method') !== null
                        ? (self::METHOD_LABELS[$record->getAttribute('paid_method')] ?? (string) $record->getAttribute('paid_method'))
                        : null)
                    ->placeholder('—'),
            ])
            ->filters([
                SelectFilter::make('invoice_type')
                    ->label('Type')
                    ->options(self::TYPE_OPTIONS)
                    ->query(fn (Builder $query, array $data): Builder => match ($data['value'] ?? null) {
                        null, '' => $query,
                        'other' => $query->whereNotIn('seller_invoices.invoice_type', [
                            SellerInvoice::TYPE_SUBSCRIPTION_FEE,
                            SellerInvoice::TYPE_LISTING_PACK,
                            SellerInvoice::TYPE_COD_COMMISSION_DEFICIT,
                        ]),
                        default => array_key_exists($data['value'], self::TYPE_OPTIONS)
                            ? $query->where('seller_invoices.invoice_type', $data['value'])
                            : $query,
                    }),
                SelectFilter::make('bill_status')
                    ->label('Status')
                    ->options(self::STATUS_OPTIONS)
                    ->query(fn (Builder $query, array $data): Builder => self::whereStatus($query, $data['value'] ?? null)),
                DateRangeFilter::make('created_at'),
            ])
            ->filtersFormColumns(2)
            ->recordActions([
                SellerDecisionActions::markBillPaidForInvoice()->after(fn () => $this->announceSellerDetailsUpdated()),
                SellerDecisionActions::checkSubmittedPaymentForInvoice()->after(fn () => $this->announceSellerDetailsUpdated()),
            ]);
    }

    /**
     * "Unpaid" excludes bills with a payment waiting for our check; those show as "Waiting for our check", as do
     * bills an older flow left in pending verification.
     */
    private static function statusOf(SellerInvoice $record): string
    {
        return match (true) {
            $record->status === SellerInvoice::STATUS_PENDING_VERIFICATION => 'waiting_check',
            $record->status === SellerInvoice::STATUS_UNPAID && (bool) $record->getAttribute('has_payment_to_check') => 'waiting_check',
            $record->status === SellerInvoice::STATUS_UNPAID => 'unpaid',
            default => (string) $record->status,
        };
    }

    private static function whereStatus(Builder $query, mixed $status): Builder
    {
        $paymentToCheck = fn (Builder $payments): Builder => $payments->where('status', SellerPayment::STATUS_PENDING_VERIFICATION);

        return match ($status) {
            'unpaid' => $query->where('seller_invoices.status', SellerInvoice::STATUS_UNPAID)->whereDoesntHave('payments', $paymentToCheck),
            'waiting_check' => $query->where(fn (Builder $inner): Builder => $inner
                ->where('seller_invoices.status', SellerInvoice::STATUS_PENDING_VERIFICATION)
                ->orWhere(fn (Builder $unpaid): Builder => $unpaid
                    ->where('seller_invoices.status', SellerInvoice::STATUS_UNPAID)
                    ->whereHas('payments', $paymentToCheck))),
            SellerInvoice::STATUS_PAID, SellerInvoice::STATUS_VOID, SellerInvoice::STATUS_REFUNDED => $query->where('seller_invoices.status', $status),
            default => $query,
        };
    }

    private function planHeader(): View
    {
        /** @var SellerProfile $profile */
        $profile = $this->getOwnerRecord();
        $seller = $profile->user;
        $subscription = $seller?->activeSellerSubscription;
        $terms = $seller ? app(SellerTermsSummary::class)->forSeller($seller) : null;

        $nextPayment = 'Nothing due';
        if ($terms !== null && $terms['next_payment_amount'] !== null) {
            $nextPayment = Money::taka($terms['next_payment_amount']).' · '
                .($terms['next_payment_is_bill'] ? 'unpaid bill, due ' : 'renewal on ')
                .($terms['next_payment_date']?->format('j M Y') ?? '—');
        }

        return view('filament.admin.resources.seller-profiles._bills-header', [
            'plan' => $subscription?->plan?->name ?? 'No plan',
            'status' => match ($subscription?->status) {
                SellerSubscription::STATUS_ACTIVE => 'Active',
                SellerSubscription::STATUS_GRACE_PERIOD => 'Grace period',
                SellerSubscription::STATUS_PAYMENT_DUE => 'Payment due',
                null => 'No subscription',
                default => str((string) $subscription->status)->replace('_', ' ')->ucfirst()->toString(),
            },
            'nextPayment' => $nextPayment,
        ]);
    }
}

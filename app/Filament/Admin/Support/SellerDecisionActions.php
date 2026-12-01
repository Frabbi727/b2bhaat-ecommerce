<?php

declare(strict_types=1);

namespace App\Filament\Admin\Support;

use App\Models\SellerAdminNote;
use App\Models\SellerInvoice;
use App\Models\SellerPayment;
use App\Models\SellerProfile;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Services\Escrow\EscrowLedgerService;
use App\Services\Formatting\Money;
use App\Services\Monetization\MonetizationSuspensionService;
use App\Services\Monetization\SellerInvoiceSettlementService;
use App\Services\Sellers\SellerNoteRecorder;
use App\Services\Sellers\SellerPaymentReminder;
use Closure;
use DomainException;
use Filament\Actions\Action;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Collection;

/**
 * The decisions an admin makes about a seller (check a payment, suspend, pay out, ...), built once so the seller
 * details page and the older list screens run identical code. The services write the seller history notes.
 */
class SellerDecisionActions
{
    private const PAYMENT_PROOF_DESCRIPTION = 'Find the TrxID or deposit in the bKash, Nagad or bank statement before approving. Approving marks the bill paid.';

    public static function checkSubmittedPayment(): Action
    {
        return Action::make('checkSubmittedPayment')
            ->label('Check payment')
            ->icon(Heroicon::OutlinedShieldCheck)
            ->color('warning')
            ->visible(fn (SellerProfile $record): bool => self::submittedPayments($record)->isNotEmpty())
            ->modalHeading('Check a payment the seller sent')
            ->modalDescription(self::PAYMENT_PROOF_DESCRIPTION)
            ->schema(self::paymentProofFields(fn (SellerProfile $record): Collection => self::submittedPayments($record)))
            ->action(function (SellerProfile $record, array $data): void {
                self::decideSubmittedPayment(self::submittedPayments($record)->firstWhere('id', (int) ($data['payment_id'] ?? 0)), $data);
            });
    }

    /**
     * Check payment proof for one bill, from a row of the bills table.
     */
    public static function checkSubmittedPaymentForInvoice(): Action
    {
        return Action::make('checkSubmittedPayment')
            ->label('Check payment proof')
            ->icon(Heroicon::OutlinedShieldCheck)
            ->color('warning')
            ->visible(fn (SellerInvoice $record): bool => $record->status === SellerInvoice::STATUS_UNPAID && self::hasPaymentToCheck($record))
            ->modalHeading(fn (SellerInvoice $record): string => 'Check the payment sent for bill #'.$record->invoice_number)
            ->modalDescription(self::PAYMENT_PROOF_DESCRIPTION)
            ->schema(self::paymentProofFields(fn (SellerInvoice $record): Collection => self::submittedPaymentsForInvoice($record)))
            ->action(function (SellerInvoice $record, array $data): void {
                self::decideSubmittedPayment(self::submittedPaymentsForInvoice($record)->firstWhere('id', (int) ($data['payment_id'] ?? 0)), $data);
            });
    }

    public static function markBillPaid(): Action
    {
        return Action::make('markBillPaid')
            ->label('Mark bill paid')
            ->icon(Heroicon::OutlinedCurrencyBangladeshi)
            ->color('primary')
            ->schema([
                Select::make('invoice_id')
                    ->label('Bill being paid')
                    ->options(fn (SellerProfile $record): array => self::unpaidBillOptions($record))
                    ->default(fn (SellerProfile $record): ?int => array_key_first(self::unpaidBillOptions($record)))
                    ->helperText('The payment must be for the full bill amount.')
                    ->required(),
                ...self::offlinePaymentFields(),
            ])
            ->action(function (SellerProfile $record, array $data): void {
                $seller = $record->user;
                if (! $seller) {
                    return;
                }

                $invoice = SellerInvoice::where('seller_id', $seller->id)
                    ->where('status', SellerInvoice::STATUS_UNPAID)
                    ->find($data['invoice_id'] ?? null);

                self::recordOfflinePayment($seller, $invoice, $data);
            });
    }

    /**
     * Mark one bill paid, from a row of the bills table.
     */
    public static function markBillPaidForInvoice(): Action
    {
        return Action::make('markBillPaid')
            ->label('Mark bill paid')
            ->icon(Heroicon::OutlinedCurrencyBangladeshi)
            ->color('primary')
            ->visible(fn (SellerInvoice $record): bool => $record->status === SellerInvoice::STATUS_UNPAID && ! self::hasPaymentToCheck($record))
            ->modalHeading(fn (SellerInvoice $record): string => 'Mark bill #'.$record->invoice_number.' paid ('.Money::taka($record->total_amount).')')
            ->modalDescription('The payment must be for the full bill amount.')
            ->schema(self::offlinePaymentFields())
            ->action(function (SellerInvoice $record, array $data): void {
                $seller = $record->seller;
                if (! $seller) {
                    return;
                }

                $invoice = SellerInvoice::where('seller_id', $seller->id)
                    ->where('status', SellerInvoice::STATUS_UNPAID)
                    ->find($record->getKey());

                self::recordOfflinePayment($seller, $invoice, $data);
            });
    }

    public static function extendGrace(): Action
    {
        return Action::make('extendGrace')
            ->label('Extend Grace Period')
            ->icon(Heroicon::OutlinedClock)
            ->schema([
                TextInput::make('days')
                    ->label('Extra Grace Days')
                    ->numeric()
                    ->default(3)
                    ->required(),
            ])
            ->visible(fn (SellerProfile $record): bool => $record->monetization_status === 'grace_period')
            ->action(function (SellerProfile $record, array $data): void {
                if (! $record->user) {
                    Notification::make()->title('This seller has no user account')->warning()->send();

                    return;
                }

                try {
                    app(MonetizationSuspensionService::class)->extendGrace($record->user, (int) $data['days'], auth()->user());
                } catch (DomainException $exception) {
                    Notification::make()->title($exception->getMessage())->danger()->send();

                    return;
                }

                Notification::make()->title('Grace period extended')->success()->send();
            });
    }

    public static function suspend(): Action
    {
        return Action::make('suspend')
            ->label('Suspend')
            ->icon(Heroicon::OutlinedNoSymbol)
            ->color('danger')
            ->visible(fn (SellerProfile $record): bool => $record->monetization_status !== 'suspended')
            ->modalHeading('Suspend Seller Selling Privileges')
            ->modalDescription('This will immediately snapshot all active products, set them inactive, and hide the store from the customer-facing storefront.')
            ->schema([
                Textarea::make('reason')
                    ->label('Suspension Reason')
                    ->required()
                    ->minLength(5)
                    ->maxLength(500),
            ])
            ->action(function (SellerProfile $record, array $data): void {
                if (! $record->user) {
                    return;
                }

                try {
                    app(MonetizationSuspensionService::class)->suspendSeller($record->user, $data['reason'], auth()->user());
                } catch (DomainException $exception) {
                    Notification::make()->title($exception->getMessage())->warning()->send();

                    return;
                }

                Notification::make()->title('Seller successfully suspended')->success()->send();
            });
    }

    public static function restore(): Action
    {
        return Action::make('restore')
            ->label('Restore')
            ->icon(Heroicon::OutlinedCheckCircle)
            ->color('success')
            ->requiresConfirmation()
            ->visible(fn (SellerProfile $record): bool => $record->monetization_status === 'suspended')
            ->action(function (SellerProfile $record): void {
                if ($record->user) {
                    $restored = app(MonetizationSuspensionService::class)->restoreSeller($record->user, auth()->user());
                    Notification::make()
                        ->title('Seller successfully restored')
                        ->body(count($restored).' previously active products have been reactivated.')
                        ->success()
                        ->send();
                }
            });
    }

    public static function addNote(): Action
    {
        return Action::make('addNote')
            ->label('Add note')
            ->icon(Heroicon::OutlinedPencilSquare)
            ->color('gray')
            ->schema([
                Textarea::make('body')
                    ->label('Note')
                    ->required()
                    ->maxLength(1000),
            ])
            ->action(function (SellerProfile $record, array $data): void {
                app(SellerNoteRecorder::class)->record($record->user_id, SellerAdminNote::KIND_NOTE, $data['body'], auth()->user());

                Notification::make()->title('Note added')->success()->send();
            });
    }

    /**
     * Texts the seller a payment reminder the admin can edit first. Once a reminder went out in the last 24 hours, or
     * when the seller owes us but has no valid phone number, the button stays visible but disabled, saying why.
     */
    public static function sendReminder(): Action
    {
        return Action::make('sendReminder')
            ->label('Send reminder')
            ->icon(Heroicon::OutlinedChatBubbleLeftEllipsis)
            ->color('warning')
            ->visible(fn (SellerProfile $record): bool => $record->user !== null
                && (app(SellerPaymentReminder::class)->canSend($record->user)
                    || app(SellerPaymentReminder::class)->isRateLimited($record->user)
                    || app(SellerPaymentReminder::class)->isMissingPhone($record->user)))
            ->disabled(fn (SellerProfile $record): bool => $record->user === null || ! app(SellerPaymentReminder::class)->canSend($record->user))
            ->tooltip(function (SellerProfile $record): ?string {
                $reminder = app(SellerPaymentReminder::class);

                return match (true) {
                    $record->user === null => null,
                    $reminder->isMissingPhone($record->user) => 'No phone number on file',
                    $reminder->isRateLimited($record->user) => 'Sent today at '.$reminder->lastSentAt($record->user)?->timezone(config('app.display_timezone'))->format('g:i a'),
                    default => null,
                };
            })
            ->modalHeading('Send a payment reminder')
            ->modalDescription('This text message goes to the seller now. You can change the words first.')
            ->modalSubmitActionLabel('Send reminder')
            ->schema([
                Textarea::make('message')
                    ->label('Message')
                    ->default(fn (SellerProfile $record): string => $record->user ? app(SellerPaymentReminder::class)->preview($record->user) : '')
                    ->rows(5)
                    ->maxLength(480)
                    ->required(),
            ])
            ->action(function (SellerProfile $record, array $data): void {
                if (! $record->user) {
                    Notification::make()->title('This seller has no user account')->warning()->send();

                    return;
                }

                try {
                    app(SellerPaymentReminder::class)->send($record->user, (string) $data['message'], auth()->user());
                } catch (DomainException $exception) {
                    Notification::make()->title('Reminder not sent')->body($exception->getMessage())->danger()->send();

                    return;
                }

                Notification::make()->title('Reminder sent')->success()->send();
            });
    }

    /**
     * Pays out the seller's oldest pending payout request.
     */
    public static function payOut(): Action
    {
        return self::disburseAction('payOut', fn (SellerProfile $record): ?WalletTransaction => self::oldestPendingPayout($record));
    }

    /**
     * Rejects the seller's oldest pending payout request.
     */
    public static function rejectPayout(): Action
    {
        return self::rejectAction('rejectPayout', fn (SellerProfile $record): ?WalletTransaction => self::oldestPendingPayout($record));
    }

    public static function payOutTransaction(): Action
    {
        return self::disburseAction('disburse', fn (WalletTransaction $record): WalletTransaction => $record);
    }

    public static function rejectPayoutTransaction(): Action
    {
        return self::rejectAction('reject', fn (WalletTransaction $record): WalletTransaction => $record);
    }

    /**
     * MON-11: payments the seller sent for checking, oldest first.
     *
     * @return Collection<int, SellerPayment>
     */
    public static function submittedPayments(SellerProfile $record): Collection
    {
        if (! $record->user_id) {
            return new Collection;
        }

        return SellerPayment::with('invoice:id,invoice_number')
            ->where('seller_id', $record->user_id)
            ->where('status', SellerPayment::STATUS_PENDING_VERIFICATION)
            ->oldest('id')
            ->get();
    }

    /**
     * The seller's unpaid bills, newest first, labelled with number, type, amount and due date (MON-6).
     *
     * @return array<int, string>
     */
    public static function unpaidBillOptions(SellerProfile $record): array
    {
        if (! $record->user_id) {
            return [];
        }

        return SellerInvoice::where('seller_id', $record->user_id)
            ->where('status', SellerInvoice::STATUS_UNPAID)
            ->latest('id')
            ->get()
            ->mapWithKeys(fn (SellerInvoice $invoice): array => [
                $invoice->id => sprintf(
                    '#%s · %s · ৳%s · due %s',
                    $invoice->invoice_number,
                    str_replace('_', ' ', (string) $invoice->invoice_type),
                    number_format((float) $invoice->total_amount, 2),
                    $invoice->due_date?->format('d M Y') ?? '—',
                ),
            ])
            ->all();
    }

    /**
     * Whether the seller sent a payment for this bill that waits for our check. Uses the `has_payment_to_check`
     * attribute the bills table selects, and queries only when it is missing.
     */
    public static function hasPaymentToCheck(SellerInvoice $invoice): bool
    {
        if (array_key_exists('has_payment_to_check', $invoice->getAttributes())) {
            return (bool) $invoice->getAttribute('has_payment_to_check');
        }

        return self::submittedPaymentsForInvoice($invoice)->isNotEmpty();
    }

    /**
     * Payments the seller sent for checking on one bill, oldest first.
     *
     * @return Collection<int, SellerPayment>
     */
    public static function submittedPaymentsForInvoice(SellerInvoice $invoice): Collection
    {
        return SellerPayment::with('invoice:id,invoice_number')
            ->where('seller_id', $invoice->seller_id)
            ->where('invoice_id', $invoice->getKey())
            ->where('status', SellerPayment::STATUS_PENDING_VERIFICATION)
            ->oldest('id')
            ->get();
    }

    /**
     * @param  Closure(mixed): Collection<int, SellerPayment>  $payments
     * @return list<Component>
     */
    private static function paymentProofFields(Closure $payments): array
    {
        return [
            Select::make('payment_id')
                ->label('Payment')
                ->options(fn (SellerProfile|SellerInvoice $record): array => $payments($record)
                    ->mapWithKeys(fn (SellerPayment $payment): array => [$payment->id => sprintf(
                        '%s %s · %s · bill #%s',
                        SellerInvoiceSettlementService::SUBMITTABLE_METHODS[$payment->payment_method] ?? $payment->payment_method,
                        $payment->transaction_reference,
                        Money::taka($payment->amount),
                        $payment->invoice?->invoice_number ?? $payment->invoice_id,
                    )])
                    ->all())
                ->default(fn (SellerProfile|SellerInvoice $record): ?int => $payments($record)->first()?->id)
                ->required(),
            Radio::make('decision')
                ->label('Result')
                ->options([
                    'approve' => 'Found it: mark the bill paid',
                    'reject' => 'Not found: reject it',
                ])
                ->live()
                ->required(),
            Textarea::make('reason')
                ->label('Why it was rejected (the seller sees this)')
                ->maxLength(500)
                ->visible(fn (Get $get): bool => $get('decision') === 'reject')
                ->required(fn (Get $get): bool => $get('decision') === 'reject'),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private static function decideSubmittedPayment(?SellerPayment $payment, array $data): void
    {
        if (! $payment) {
            Notification::make()->title('Payment not found')->body('It may have been checked already. Nothing was changed.')->warning()->send();

            return;
        }

        $settlement = app(SellerInvoiceSettlementService::class);

        try {
            if ($data['decision'] === 'approve') {
                $settlement->approveSubmittedPayment($payment, auth()->user());
                Notification::make()->title('Payment approved and bill marked paid')->success()->send();
            } else {
                $settlement->rejectSubmittedPayment($payment, auth()->user(), (string) $data['reason']);
                Notification::make()->title('Payment rejected')->body('The bill stays unpaid and the seller can send another reference.')->warning()->send();
            }
        } catch (DomainException $exception) {
            Notification::make()->title('Payment not checked')->body($exception->getMessage())->danger()->send();
        }
    }

    /**
     * @return list<Component>
     */
    private static function offlinePaymentFields(): array
    {
        return [
            Select::make('payment_method')
                ->label('Payment Channel')
                ->options([
                    'bkash' => 'bKash MFS',
                    'nagad' => 'Nagad MFS',
                    'bank_wire' => 'Bank Wire / Deposit',
                    'admin_waiver' => 'Admin Fee Waiver',
                ])
                ->live()
                ->required(),

            TextInput::make('amount')
                ->label('Amount Received (৳)')
                ->numeric()
                ->prefix('৳')
                ->hidden(fn (Get $get): bool => $get('payment_method') === 'admin_waiver')
                ->required(fn (Get $get): bool => $get('payment_method') !== 'admin_waiver'),

            TextInput::make('transaction_reference')
                ->label('TrxID / Deposit Slip #')
                ->helperText('Each reference can be recorded only once.')
                ->maxLength(100)
                ->hidden(fn (Get $get): bool => $get('payment_method') === 'admin_waiver')
                ->required(fn (Get $get): bool => $get('payment_method') !== 'admin_waiver'),

            Textarea::make('notes')
                ->label('Admin Verification Notes')
                ->maxLength(500),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private static function recordOfflinePayment(User $seller, ?SellerInvoice $invoice, array $data): void
    {
        if (! $invoice) {
            Notification::make()
                ->title('No unpaid bill')
                ->body('This seller has no unpaid bill, so nothing was recorded.')
                ->warning()
                ->send();

            return;
        }

        try {
            app(SellerInvoiceSettlementService::class)->recordOfflinePayment($seller, $invoice->id, $data, auth()->user());
        } catch (DomainException $exception) {
            Notification::make()->title('Payment not recorded')->body($exception->getMessage())->danger()->send();

            return;
        }

        Notification::make()->title('Offline payment recorded and seller account updated')->success()->send();
    }

    /**
     * Pins the payout the admin was shown when the modal opened.
     *
     * @param  callable(SellerProfile|WalletTransaction): ?WalletTransaction  $resolvePayout
     */
    private static function payoutIdField(callable $resolvePayout): Hidden
    {
        return Hidden::make('payout_id')->default(fn (SellerProfile|WalletTransaction $record): ?int => $resolvePayout($record)?->id);
    }

    /**
     * The payout the modal was opened for, or null when it is gone or already handled.
     *
     * @param  array<string, mixed>  $data
     */
    private static function pinnedPayout(SellerProfile|WalletTransaction $record, array $data): ?WalletTransaction
    {
        if ($record instanceof WalletTransaction) {
            return $record;
        }

        $payout = WalletTransaction::query()
            ->whereKey((int) ($data['payout_id'] ?? 0))
            ->whereHas('wallet', fn ($query) => $query->where('seller_id', $record->user_id))
            ->first();

        return $payout?->isPendingPayout() ? $payout : null;
    }

    private static function notifyPayoutAlreadyHandled(): void
    {
        Notification::make()
            ->title('Payout already handled')
            ->body('It was paid or rejected while this window was open. Nothing was changed.')
            ->warning()
            ->send();
    }

    private static function oldestPendingPayout(SellerProfile $record): ?WalletTransaction
    {
        if (! $record->user_id) {
            return null;
        }

        return WalletTransaction::query()
            ->where('transaction_type', WalletTransaction::TYPE_PAYOUT)
            ->where('status', WalletTransaction::STATUS_REQUESTED)
            ->whereHas('wallet', fn ($query) => $query->where('seller_id', $record->user_id))
            ->oldest('id')
            ->first();
    }

    /**
     * @param  callable(mixed): ?WalletTransaction  $resolvePayout
     */
    private static function disburseAction(string $name, callable $resolvePayout): Action
    {
        return Action::make($name)
            ->label('Mark as paid')
            ->button()
            ->icon('heroicon-o-check-badge')
            ->color('success')
            ->modalHeading(fn (SellerProfile|WalletTransaction $record): string => 'Mark ৳'.number_format((float) $resolvePayout($record)?->amount, 2).' as paid')
            ->modalDescription(fn (SellerProfile|WalletTransaction $record): ?string => $resolvePayout($record)?->reference_note)
            ->modalSubmitActionLabel('Mark as paid')
            ->visible(fn (SellerProfile|WalletTransaction $record): bool => $resolvePayout($record)?->isPendingPayout() === true)
            ->schema([
                self::payoutIdField($resolvePayout),
                Select::make('channel')
                    ->label('Disbursement Channel')
                    ->options([
                        'bank' => 'Bank transfer',
                        'bkash' => 'bKash (from our bKash/Nagad wallet)',
                        'nagad' => 'Nagad (from our bKash/Nagad wallet)',
                    ])
                    ->default('bank')
                    ->required(),
                TextInput::make('transaction_id')
                    ->label('Transaction ID (TrxID)')
                    ->helperText('From the bKash, Nagad or bank transfer you just made. The seller sees it.')
                    ->placeholder('e.g. 9K28X912 or BEFTN-0012')
                    ->required(),
            ])
            ->action(function (SellerProfile|WalletTransaction $record, array $data): void {
                $payout = self::pinnedPayout($record, $data);

                if (! $payout) {
                    self::notifyPayoutAlreadyHandled();

                    return;
                }

                $channel = (string) ($data['channel'] ?? 'bank');
                $channelLabel = match ($channel) {
                    'bkash' => 'bKash',
                    'nagad' => 'Nagad',
                    default => 'Bank Transfer',
                };

                try {
                    app(EscrowLedgerService::class)->disbursePayout($payout, (string) $data['transaction_id'], $channel);
                } catch (\Throwable $exception) {
                    Notification::make()->title('Payout not disbursed')->body($exception->getMessage())->danger()->send();

                    return;
                }

                Notification::make()
                    ->title('Payout marked as paid')
                    ->body("Disbursed ৳{$payout->amount} via {$channelLabel} with TrxID: {$data['transaction_id']}.")
                    ->success()
                    ->send();
            });
    }

    /**
     * @param  callable(mixed): ?WalletTransaction  $resolvePayout
     */
    private static function rejectAction(string $name, callable $resolvePayout): Action
    {
        return Action::make($name)
            ->label('Reject')
            ->icon('heroicon-o-x-circle')
            ->color('danger')
            ->modalHeading(fn (SellerProfile|WalletTransaction $record): string => 'Reject this payout request?')
            ->modalDescription('The money goes back to the seller’s available balance.')
            ->modalSubmitActionLabel('Reject request')
            ->visible(fn (SellerProfile|WalletTransaction $record): bool => $resolvePayout($record)?->isPendingPayout() === true)
            ->schema([
                self::payoutIdField($resolvePayout),
                TextInput::make('reason')
                    ->label('Reason shown to the seller')
                    ->required()
                    ->maxLength(255),
            ])
            ->action(function (SellerProfile|WalletTransaction $record, array $data): void {
                $payout = self::pinnedPayout($record, $data);

                if (! $payout) {
                    self::notifyPayoutAlreadyHandled();

                    return;
                }

                try {
                    app(EscrowLedgerService::class)->rejectPayout($payout, (string) $data['reason']);
                } catch (\Throwable $exception) {
                    Notification::make()->title('Payout not rejected')->body($exception->getMessage())->danger()->send();

                    return;
                }

                Notification::make()
                    ->title('Payout rejected')
                    ->body("৳{$payout->amount} returned to the seller's available balance.")
                    ->warning()
                    ->send();
            });
    }
}

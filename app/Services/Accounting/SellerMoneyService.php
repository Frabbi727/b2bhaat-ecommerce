<?php

declare(strict_types=1);

namespace App\Services\Accounting;

use App\Enums\Accounting\AccountingEvent;
use App\Enums\Accounting\JournalEntryStatus;
use App\Models\Accounting\AccountingJournalEntry;
use App\Models\SellerInvoice;
use App\Models\WalletTransaction;
use Carbon\Carbon;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * F5 (2026-11-20 finance audit): one seller's money for the admin, on one page, never mixed: what we owe them,
 * what they owe us, what we have paid them, and their bills. Balances come from the ledger through
 * SellerLedgerStatementService, the same figures the seller sees on their own statement.
 */
class SellerMoneyService
{
    public function __construct(private readonly SellerLedgerStatementService $statement) {}

    /**
     * @return array<string, mixed>
     */
    public function summary(int $sellerId): array
    {
        $ledger = $this->statement->summary($sellerId);
        $netPoisha = (int) round(($ledger['escrow_held'] + $ledger['available_balance'] + $ledger['pending_payouts']) * 100);

        $bills = SellerInvoice::query()
            ->where('seller_id', $sellerId)
            ->whereIn('status', [SellerInvoice::STATUS_UNPAID, SellerInvoice::STATUS_PENDING_VERIFICATION])
            ->orderBy('due_date')
            ->get(['id', 'invoice_number', 'invoice_type', 'total_amount', 'status', 'due_date']);

        $unbookedPoisha = (int) round($bills
            ->whereIn('invoice_type', MoneyOverviewService::UNBOOKED_BILL_TYPES)
            ->sum(fn (SellerInvoice $bill): float => (float) $bill->total_amount) * 100);

        $lastPayout = WalletTransaction::query()
            ->whereHas('wallet', fn ($query) => $query->where('seller_id', $sellerId))
            ->where('transaction_type', WalletTransaction::TYPE_PAYOUT)
            ->where('status', WalletTransaction::STATUS_DISBURSED)
            ->latest('id')
            ->first(['id', 'amount', 'updated_at']);

        $today = Carbon::now(config('app.display_timezone'))->toDateString();

        return [
            'owed_to_them' => [
                'total' => max($netPoisha, 0) / 100.0,
                'on_hold' => $ledger['escrow_held'],
                'ready' => $ledger['available_balance'],
                'requested' => $ledger['pending_payouts'],
            ],
            'they_owe_us' => [
                'total' => (max(-$netPoisha, 0) + $unbookedPoisha) / 100.0,
                'from_balance' => max(-$netPoisha, 0) / 100.0,
                'unpaid_bills' => $unbookedPoisha / 100.0,
            ],
            'paid_to_them' => [
                'total' => $ledger['total_withdrawn'],
                'last_amount' => $lastPayout ? (float) $lastPayout->amount : null,
                'last_date' => $lastPayout?->updated_at?->timezone(config('app.display_timezone'))->format('d M Y'),
            ],
            'earned' => $ledger['net_earnings'],
            'fees_paid_from_balance' => $ledger['fees_paid_from_balance'],
            'bills' => $bills->map(fn (SellerInvoice $bill): array => [
                'number' => $bill->invoice_number,
                'type' => match ($bill->invoice_type) {
                    SellerInvoice::TYPE_SUBSCRIPTION_FEE => 'Plan fee',
                    SellerInvoice::TYPE_LISTING_PACK => 'Listing pack',
                    SellerInvoice::TYPE_COD_COMMISSION_DEFICIT => 'Commission on cash they collected',
                    default => 'Other fee',
                },
                'amount' => (float) $bill->total_amount,
                'due' => $bill->due_date?->format('d M Y'),
                'is_overdue' => $bill->status === SellerInvoice::STATUS_UNPAID && $bill->due_date !== null && $bill->due_date->toDateString() < $today,
                'is_waiting_check' => $bill->status === SellerInvoice::STATUS_PENDING_VERIFICATION,
                'in_balance' => $bill->invoice_type === SellerInvoice::TYPE_COD_COMMISSION_DEFICIT,
            ])->all(),
            'is_consistent' => $ledger['is_consistent'],
        ];
    }

    /**
     * The seller's money movements, newest first, one row per journal entry, each with what it changed and the
     * balance after it (on hold + ready + requested, so a release from on hold to ready shows no change).
     *
     * With `$from`/`$to` (Y-m-d, inclusive) and `$event` the rows are filtered, but each row's balance_after is still
     * the true balance after that entry.
     *
     * @return list<array{entry_id: int, entry_number: string, date: string, event: string, description: string, sub_order_number: ?string, change: float, moved: bool, balance_after: float}>
     */
    public function timeline(int $sellerId, int $limit = 50, ?string $from = null, ?string $to = null, ?string $event = null): array
    {
        $slugs = [SellerBalanceService::ESCROW, SellerBalanceService::WALLET, SellerBalanceService::RESERVED];

        $rows = DB::table('accounting_journal_lines as lines')
            ->join('accounting_journal_entries as entries', 'entries.id', '=', 'lines.journal_entry_id')
            ->join('accounting_accounts as accounts', 'accounts.id', '=', 'lines.account_id')
            ->leftJoin('sub_orders', 'sub_orders.id', '=', 'lines.sub_order_id')
            ->where('lines.seller_id', $sellerId)
            ->whereIn('entries.status', [JournalEntryStatus::POSTED->value, JournalEntryStatus::REVERSED->value])
            ->whereIn('accounts.system_slug', $slugs)
            ->when($from !== null, fn (Builder $query) => $query->where('entries.entry_date', '>=', $from))
            ->when($to !== null, fn (Builder $query) => $query->where('entries.entry_date', '<=', $to))
            ->when($event !== null, fn (Builder $query) => $query->where('entries.financial_event', $event))
            ->groupBy('entries.id', 'entries.journal_number', 'entries.entry_date', 'entries.financial_event', 'entries.description')
            ->select('entries.id', 'entries.journal_number', 'entries.entry_date', 'entries.financial_event', 'entries.description')
            ->selectRaw('MAX(sub_orders.sub_order_number) as sub_order_number')
            ->selectRaw('COALESCE(SUM(lines.credit), 0) - COALESCE(SUM(lines.debit), 0) as net_change')
            ->selectRaw('COALESCE(SUM(lines.credit), 0) + COALESCE(SUM(lines.debit), 0) as moved')
            ->orderByDesc('entries.entry_date')
            ->orderByDesc('entries.id')
            ->limit($limit)
            ->get();

        $ledger = $this->statement->summary($sellerId);
        $currentPoisha = (int) round(($ledger['escrow_held'] + $ledger['available_balance'] + $ledger['pending_payouts']) * 100);
        $balancePoisha = $currentPoisha;

        // Without an event filter the rows are consecutive (a date range cuts only older and newer entries away), so
        // one aggregate places the newest row and the rest follow by walking down. An event filter leaves gaps, so
        // each row then needs its own aggregate (at most one page of rows).
        $isEventFiltered = $event !== null;
        $first = $rows->first();

        if (! $isEventFiltered && $first !== null && ($from !== null || $to !== null)) {
            $balancePoisha = $currentPoisha - $this->changeAfterPoisha($sellerId, (string) $first->entry_date, (int) $first->id, $slugs);
        }

        $timeline = [];
        foreach ($rows as $row) {
            $changePoisha = (int) round(((float) $row->net_change) * 100);

            if ($isEventFiltered) {
                // Rows are not consecutive, so the balance after this entry is today's balance less everything newer
                $balancePoisha = $currentPoisha - $this->changeAfterPoisha($sellerId, (string) $row->entry_date, (int) $row->id, $slugs);
            }

            $timeline[] = [
                'entry_id' => (int) $row->id,
                'entry_number' => (string) $row->journal_number,
                'date' => Carbon::parse($row->entry_date)->format('d M Y'),
                'event' => self::eventLabel((string) $row->financial_event),
                'description' => (string) $row->description,
                'sub_order_number' => $row->sub_order_number,
                'change' => $changePoisha / 100.0,
                'moved' => $changePoisha === 0 && (float) $row->moved > 0,
                'balance_after' => $balancePoisha / 100.0,
            ];

            $balancePoisha -= $changePoisha;
        }

        return $timeline;
    }

    /**
     * Net change in poisha of the given accounts from entries newer than (date, id), newest-first order.
     *
     * @param  list<string>  $slugs
     */
    private function changeAfterPoisha(int $sellerId, string $entryDate, int $entryId, array $slugs): int
    {
        $row = DB::table('accounting_journal_lines as lines')
            ->join('accounting_journal_entries as entries', 'entries.id', '=', 'lines.journal_entry_id')
            ->join('accounting_accounts as accounts', 'accounts.id', '=', 'lines.account_id')
            ->where('lines.seller_id', $sellerId)
            ->whereIn('entries.status', [JournalEntryStatus::POSTED->value, JournalEntryStatus::REVERSED->value])
            ->whereIn('accounts.system_slug', $slugs)
            ->where(fn (Builder $query) => $query
                ->where('entries.entry_date', '>', $entryDate)
                ->orWhere(fn (Builder $same) => $same->where('entries.entry_date', '=', $entryDate)->where('entries.id', '>', $entryId)))
            ->selectRaw('COALESCE(SUM(lines.credit), 0) - COALESCE(SUM(lines.debit), 0) as net_change')
            ->first();

        return (int) round(((float) $row->net_change) * 100);
    }

    /**
     * Figures for one seller over a period (Y-m-d in the display timezone, inclusive), all from the journal except
     * the order count and value. Commission is net of refunds. "Owed" is the commission on cash the seller kept
     * themselves, but never more than the part of the balance below zero left after newer self-delivered
     * commission, so it cannot be counted twice with money they have already paid back, and ranges added together
     * never owe more than the balance below zero.
     *
     * @return array{orders_count: int, orders_value: float, commission_net: float, commission_owed: float, commission_received: float, paid_to_them: float}
     */
    public function periodFigures(int $sellerId, string $from, string $to): array
    {
        $displayTimezone = (string) config('app.display_timezone');
        $start = Carbon::parse($from, $displayTimezone)->startOfDay()->timezone(config('app.timezone'));
        $end = Carbon::parse($to, $displayTimezone)->endOfDay()->timezone(config('app.timezone'));

        $orders = DB::table('sub_orders')
            ->where('seller_id', $sellerId)
            ->whereBetween('created_at', [$start, $end])
            ->selectRaw('COUNT(*) as orders_count, COALESCE(SUM(subtotal), 0) as orders_value')
            ->first();

        $commissionNet = $this->periodNetPoisha($sellerId, $from, $to, 'commission_revenue', credit: true);

        $selfDelivered = $this->periodNetPoisha($sellerId, $from, $to, 'commission_revenue', credit: true, selfDeliveredOnly: true);

        // Today's deficit is allocated newest first: self-delivered commission booked after this range claims its
        // share before this range does, so an older range never shows a deficit a newer one caused.
        $selfDeliveredAfter = $this->periodNetPoisha($sellerId, Carbon::parse($to)->addDay()->toDateString(), null, 'commission_revenue', credit: true, selfDeliveredOnly: true);

        $ledger = $this->statement->summary($sellerId);
        $netNow = (int) round(($ledger['escrow_held'] + $ledger['available_balance'] + $ledger['pending_payouts']) * 100);
        $owed = max(min($selfDelivered, max($commissionNet, 0), max(-$netNow, 0) - $selfDeliveredAfter), 0);

        $paid = $this->periodNetPoisha(
            $sellerId, $from, $to, 'reserved_payout_payable', credit: false, event: AccountingEvent::PAYOUT_DISBURSED->value,
        );

        return [
            'orders_count' => (int) ($orders->orders_count ?? 0),
            'orders_value' => (float) ($orders->orders_value ?? 0),
            'commission_net' => $commissionNet / 100.0,
            'commission_owed' => $owed / 100.0,
            'commission_received' => ($commissionNet - $owed) / 100.0,
            'paid_to_them' => $paid / 100.0,
        ];
    }

    /**
     * One row per journal entry that touched the seller's commission, with the amount (credit less debit).
     */
    public function commissionLinesQuery(int $sellerId): Builder
    {
        return DB::table('accounting_journal_lines as lines')
            ->join('accounting_journal_entries as entries', 'entries.id', '=', 'lines.journal_entry_id')
            ->join('accounting_accounts as accounts', 'accounts.id', '=', 'lines.account_id')
            ->leftJoin('sub_orders', 'sub_orders.id', '=', 'lines.sub_order_id')
            ->where('lines.seller_id', $sellerId)
            ->whereIn('entries.status', [JournalEntryStatus::POSTED->value, JournalEntryStatus::REVERSED->value])
            ->where('accounts.system_slug', 'commission_revenue')
            ->groupBy('entries.id', 'entries.entry_date', 'entries.journal_number', 'entries.financial_event')
            ->select('entries.id as entry_id', 'entries.entry_date', 'entries.journal_number', 'entries.financial_event')
            ->selectRaw('MAX(lines.sub_order_id) as sub_order_id')
            ->selectRaw('MAX(sub_orders.sub_order_number) as sub_order_number')
            ->selectRaw('COALESCE(SUM(lines.credit), 0) - COALESCE(SUM(lines.debit), 0) as amount');
    }

    /**
     * Credit less debit (or debit less credit) in poisha on one account for the seller, entries posted or reversed
     * and dated in range (`$to` null: no end). With `$event`, a reversal counts under the event of the entry it undoes. With
     * `$selfDeliveredOnly`, only lines on self-delivered sub-orders count, whatever the event (so a return nets off).
     */
    private function periodNetPoisha(int $sellerId, string $from, ?string $to, string $slug, bool $credit, ?string $event = null, bool $selfDeliveredOnly = false): int
    {
        $row = DB::table('accounting_journal_lines as lines')
            ->join('accounting_journal_entries as entries', 'entries.id', '=', 'lines.journal_entry_id')
            ->join('accounting_accounts as accounts', 'accounts.id', '=', 'lines.account_id')
            ->leftJoin('accounting_journal_entries as originals', function ($join): void {
                $join->on('originals.id', '=', 'entries.reference_id')
                    ->where('entries.financial_event', '=', 'reversal')
                    ->where('entries.reference_type', '=', AccountingJournalEntry::class);
            })
            ->where('lines.seller_id', $sellerId)
            ->whereIn('entries.status', [JournalEntryStatus::POSTED->value, JournalEntryStatus::REVERSED->value])
            ->where('accounts.system_slug', $slug)
            ->where('entries.entry_date', '>=', $from)
            ->when($to !== null, fn (Builder $query) => $query->where('entries.entry_date', '<=', $to))
            ->when($selfDeliveredOnly, fn (Builder $query) => $query
                ->join('sub_orders', 'sub_orders.id', '=', 'lines.sub_order_id')
                ->where('sub_orders.is_self_delivered', true))
            ->when($event !== null, fn (Builder $query) => $query->whereRaw('COALESCE(originals.financial_event, entries.financial_event) = ?', [$event]))
            ->selectRaw('COALESCE(SUM(lines.debit), 0) as total_debit, COALESCE(SUM(lines.credit), 0) as total_credit')
            ->first();

        $credits = (int) round(((float) $row->total_credit) * 100);
        $debits = (int) round(((float) $row->total_debit) * 100);

        return $credit ? $credits - $debits : $debits - $credits;
    }

    public static function eventLabel(string $event): string
    {
        return match ($event) {
            AccountingEvent::COD_DELIVERED->value, AccountingEvent::ORDER_PREPAID_RECEIVED->value => 'Order delivered (money on hold)',
            AccountingEvent::COD_SELF_DELIVERED->value => 'Delivered it themselves and kept the cash (owes our commission)',
            AccountingEvent::ESCROW_RELEASED->value => 'Released after the 48-hour check',
            AccountingEvent::REFUND_PROCESSED->value => 'Refund or return taken off',
            AccountingEvent::PAYOUT_REQUESTED->value => 'Asked to withdraw',
            AccountingEvent::PAYOUT_REJECTED->value => 'Withdrawal turned down',
            AccountingEvent::PAYOUT_DISBURSED->value => 'Paid to them',
            AccountingEvent::COD_DEFICIT_PAID->value => 'Paid us what they owed',
            AccountingEvent::SUBSCRIPTION_PAID->value => 'Plan fee paid from balance',
            AccountingEvent::LISTING_PACK_PAID->value => 'Listing pack paid from balance',
            AccountingEvent::SELF_DELIVERY_FEE_MOVED->value => 'Delivery charge passed to them',
            AccountingEvent::COMMISSION_EARNED->value => 'Our commission',
            AccountingEvent::MANUAL_JOURNAL->value => 'Manual adjustment',
            'reversal' => 'Correction (reverses an earlier entry)',
            default => str($event)->replace('_', ' ')->ucfirst()->toString(),
        };
    }
}

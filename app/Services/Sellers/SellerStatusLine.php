<?php

declare(strict_types=1);

namespace App\Services\Sellers;

use App\Models\SellerPayment;
use App\Models\SellerProfile;
use App\Models\SellerSubscription;
use App\Models\WalletTransaction;
use App\Services\Formatting\Money;
use App\Services\Monetization\SellerInvoiceSettlementService;
use Illuminate\Support\Carbon;

/**
 * The one or two sentences at the top of the seller details page saying what needs the admin now, most urgent
 * first, built only from facts (the money summary, bills, payment proofs and payout requests).
 */
class SellerStatusLine
{
    public const TONE_CALM = 'calm';

    public const TONE_ATTENTION = 'attention';

    public const TONE_DANGER = 'danger';

    /**
     * @param  array<string, mixed>  $summary  SellerMoneyService::summary() for this seller
     * @return array{tone: 'calm'|'attention'|'danger', sentences: list<string>}
     */
    public static function for(SellerProfile $profile, array $summary): array
    {
        $danger = [];
        $attention = [];

        if ($profile->monetization_status === 'suspended') {
            $danger[] = 'This store is suspended.';
        }

        if (! ($summary['is_consistent'] ?? true)) {
            $danger[] = 'Their figures do not add up in the books. Check the reconciliation page.';
        }

        $owedToUs = (float) $summary['they_owe_us']['total'];
        $graceEnds = $profile->monetization_status === 'grace_period' ? self::graceEndsOn($profile) : null;
        $details = array_values(array_filter([
            self::oldestOverdueBill($summary['bills'] ?? []),
            $graceEnds ? 'grace ends '.$graceEnds : null,
        ]));

        if ($owedToUs > 0) {
            $sentence = 'We are owed '.Money::taka($owedToUs).'.';
            if ($details !== []) {
                $sentence .= ' '.ucfirst(implode('; ', $details)).'.';
            }
            $attention[] = $sentence;
        } elseif ($graceEnds) {
            $attention[] = 'In grace period; grace ends '.$graceEnds.'.';
        }

        if ($proofs = self::paymentProofsSentence($profile)) {
            $attention[] = $proofs;
        }

        if ($payouts = self::payoutRequestSentence($profile)) {
            $attention[] = $payouts;
        }

        if ($danger !== []) {
            return ['tone' => self::TONE_DANGER, 'sentences' => [...$danger, ...$attention]];
        }

        if ($attention !== []) {
            return ['tone' => self::TONE_ATTENTION, 'sentences' => $attention];
        }

        $owedToThem = (float) $summary['owed_to_them']['total'];
        if ($owedToThem > 0) {
            return ['tone' => self::TONE_CALM, 'sentences' => ['We hold '.Money::taka($owedToThem).' for them. Nothing needs your action.']];
        }

        return ['tone' => self::TONE_CALM, 'sentences' => ['All clear. Nothing owed either way.']];
    }

    /**
     * "Plan bill overdue 6 days" for the oldest overdue bill, or null when nothing is overdue. Bills arrive ordered
     * by due date, so the first overdue one is the oldest.
     *
     * @param  list<array{type: string, due: ?string, is_overdue: bool}>  $bills
     */
    private static function oldestOverdueBill(array $bills): ?string
    {
        foreach ($bills as $bill) {
            if (! $bill['is_overdue'] || $bill['due'] === null) {
                continue;
            }

            $timezone = (string) config('app.display_timezone');
            $due = Carbon::createFromFormat('d M Y', $bill['due'], $timezone)->startOfDay();
            $days = (int) $due->diffInDays(Carbon::now($timezone)->startOfDay());

            $label = match ($bill['type']) {
                'Plan fee' => 'Plan bill',
                'Listing pack' => 'Listing pack bill',
                'Commission on cash they collected' => 'Commission bill',
                default => 'Fee bill',
            };

            return sprintf('%s overdue %d %s', $label, $days, $days === 1 ? 'day' : 'days');
        }

        return null;
    }

    private static function graceEndsOn(SellerProfile $profile): ?string
    {
        $endsAt = SellerSubscription::query()
            ->where('seller_id', $profile->user_id)
            ->where('status', SellerSubscription::STATUS_GRACE_PERIOD)
            ->latest('id')
            ->value('grace_period_ends_at');

        return $endsAt ? Carbon::parse($endsAt)->timezone(config('app.display_timezone'))->format('j M') : null;
    }

    private static function paymentProofsSentence(SellerProfile $profile): ?string
    {
        $proofs = SellerPayment::query()
            ->where('seller_id', $profile->user_id)
            ->where('status', SellerPayment::STATUS_PENDING_VERIFICATION)
            ->oldest('id')
            ->limit(20)
            ->get(['id', 'payment_method', 'amount']);

        if ($proofs->isEmpty()) {
            return null;
        }

        if ($proofs->count() === 1) {
            $proof = $proofs->first();
            $method = SellerInvoiceSettlementService::SUBMITTABLE_METHODS[$proof->payment_method] ?? $proof->payment_method;

            return sprintf('1 payment proof waiting for your check (%s, %s).', $method, Money::taka($proof->amount));
        }

        $total = Money::fromPoisha((int) $proofs->sum(fn (SellerPayment $proof): int => Money::poisha($proof->amount)));

        return sprintf('%d payment proofs waiting for your check (%s in total).', $proofs->count(), Money::taka($total));
    }

    private static function payoutRequestSentence(SellerProfile $profile): ?string
    {
        $requests = WalletTransaction::query()
            ->where('transaction_type', WalletTransaction::TYPE_PAYOUT)
            ->where('status', WalletTransaction::STATUS_REQUESTED)
            ->whereHas('wallet', fn ($query) => $query->where('seller_id', $profile->user_id))
            ->selectRaw('COUNT(*) as requests_count, COALESCE(SUM(amount), 0) as requests_total, MIN(created_at) as oldest_at')
            ->first();

        $count = (int) ($requests->requests_count ?? 0);
        if ($count === 0) {
            return null;
        }

        $since = Carbon::parse($requests->oldest_at)->diffForHumans();

        return $count === 1
            ? sprintf('Withdrawal of %s requested %s.', Money::taka($requests->requests_total), $since)
            : sprintf('%d withdrawals of %s in total requested, oldest %s.', $count, Money::taka($requests->requests_total), $since);
    }
}

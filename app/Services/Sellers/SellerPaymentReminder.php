<?php

declare(strict_types=1);

namespace App\Services\Sellers;

use App\Filament\Seller\Pages\SubscriptionBilling;
use App\Jobs\SendSmsJob;
use App\Models\SellerAdminNote;
use App\Models\SmsTemplate;
use App\Models\User;
use App\Services\Accounting\SellerMoneyService;
use App\Services\Formatting\Money;
use App\Services\Sms\Support\PhoneNormalizer;
use Carbon\CarbonInterface;
use DomainException;

/**
 * Lets an admin text a seller who owes the platform money, at most once every 24 hours.
 */
class SellerPaymentReminder
{
    private const FALLBACK_TEMPLATE = 'Dear {store_name}, you owe B2Bhaat BDT {amount_owed} (due {due_date}). Please pay here: {billing_url}';

    private const TEMPLATE_KEY = 'seller_payment_reminder';

    public function __construct(private readonly SellerMoneyService $money, private readonly SellerNoteRecorder $notes) {}

    public function canSend(User $seller): bool
    {
        return $this->hasAmountOwed($seller)
            && $this->phoneFor($seller) !== null
            && ! $this->lastSentAt($seller)?->greaterThan(now()->subDay());
    }

    public function lastSentAt(User $seller): ?CarbonInterface
    {
        return SellerAdminNote::query()
            ->where('seller_id', $seller->id)
            ->where('kind', SellerAdminNote::KIND_SMS_REMINDER)
            ->latest('created_at')
            ->latest('id')
            ->value('created_at');
    }

    /**
     * True when a reminder is blocked only by the 24 hour limit.
     */
    public function isRateLimited(User $seller): bool
    {
        return $this->hasAmountOwed($seller)
            && $this->phoneFor($seller) !== null
            && $this->lastSentAt($seller)?->greaterThan(now()->subDay()) === true;
    }

    /**
     * True when the seller owes us but has no valid phone number, so no reminder can go out.
     */
    public function isMissingPhone(User $seller): bool
    {
        return $this->phoneFor($seller) === null && $this->hasAmountOwed($seller);
    }

    public function preview(User $seller): string
    {
        $summary = $this->money->summary($seller->id);
        $dueBill = collect($this->unpaidBills($summary))->first();
        $template = SmsTemplate::where('key', self::TEMPLATE_KEY)->where('is_active', true)->value('content_en');
        $text = filled($template) ? $template : self::FALLBACK_TEMPLATE;

        $values = [
            'store_name' => (string) ($seller->sellerProfile?->store_name ?? $seller->name),
            'amount_owed' => number_format($this->amountOwed($summary), 2),
            'due_date' => $dueBill['due'] ?? 'now',
            'billing_url' => SubscriptionBilling::getUrl(panel: 'seller'),
        ];

        foreach ($values as $placeholder => $value) {
            $text = str_replace('{'.$placeholder.'}', (string) $value, $text);
        }

        return $text;
    }

    public function send(User $seller, string $message, User $admin): void
    {
        $phone = $this->phoneFor($seller);

        if (! $this->canSend($seller) || $phone === null) {
            throw new DomainException('A reminder cannot be sent to this seller right now.');
        }

        $amount = $this->amountOwed($this->money->summary($seller->id));

        SendSmsJob::dispatch($phone, $message, self::TEMPLATE_KEY);

        $this->notes->record($seller->id, SellerAdminNote::KIND_SMS_REMINDER, 'Reminder SMS sent: '.Money::taka($amount), $admin);
    }

    private function hasAmountOwed(User $seller): bool
    {
        $summary = $this->money->summary($seller->id);

        return $this->amountOwed($summary) > 0 || $this->unpaidBills($summary) !== [];
    }

    /**
     * Bills the seller still has to pay: not already counted in their balance, and not waiting for a payment check.
     *
     * @param  array<string, mixed>  $summary
     * @return list<array<string, mixed>>
     */
    private function unpaidBills(array $summary): array
    {
        return array_values(array_filter($summary['bills'], fn (array $bill): bool => ! $bill['is_waiting_check']));
    }

    /**
     * What the seller owes for a reminder: the shortfall in their balance plus unpaid bills outside it.
     *
     * @param  array<string, mixed>  $summary
     */
    private function amountOwed(array $summary): float
    {
        $bills = collect($this->unpaidBills($summary))->reject(fn (array $bill): bool => $bill['in_balance'])->sum('amount');

        return round((float) $summary['they_owe_us']['from_balance'] + (float) $bills, 2);
    }

    private function phoneFor(User $seller): ?string
    {
        if (! $seller->phone || ! PhoneNormalizer::isValid($seller->phone)) {
            return null;
        }

        return PhoneNormalizer::normalize($seller->phone);
    }
}

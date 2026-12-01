@php
    $owesUs = $summary['they_owe_us'];
    $owedToThem = $summary['owed_to_them'];
    $overdueBills = collect($summary['bills'])->where('is_overdue', true)->count();
    $graceEnds = $this->graceEndsOn();
    $notes = $this->getLatestNotes();
    $kindLabels = [
        \App\Models\SellerAdminNote::KIND_NOTE => 'Note',
        \App\Models\SellerAdminNote::KIND_SMS_REMINDER => 'Reminder SMS',
        \App\Models\SellerAdminNote::KIND_SUSPENDED => 'Suspended',
        \App\Models\SellerAdminNote::KIND_RESTORED => 'Restored',
        \App\Models\SellerAdminNote::KIND_BILL_PAID => 'Bill paid',
        \App\Models\SellerAdminNote::KIND_PAYMENT_REJECTED => 'Payment rejected',
        \App\Models\SellerAdminNote::KIND_PAYOUT_PAID => 'Payout paid',
        \App\Models\SellerAdminNote::KIND_PAYOUT_REJECTED => 'Payout rejected',
        \App\Models\SellerAdminNote::KIND_GRACE_EXTENDED => 'Grace extended',
    ];
@endphp

<div class="rounded-xl border border-gray-200 bg-white p-4 dark:border-white/10 dark:bg-gray-900">
    {{-- They owe us --}}
    <section aria-label="They owe us">
        <p class="text-sm font-medium text-gray-600 dark:text-gray-400">They owe us</p>
        <p @class([
            'mt-1 font-mono text-2xl font-semibold tracking-tight tabular-nums',
            'text-gray-950 dark:text-white' => $owesUs['total'] <= 0,
            'text-warning-700 dark:text-warning-400' => $owesUs['total'] > 0,
        ])>{{ $taka($owesUs['total']) }}</p>
        <dl class="mt-2 space-y-1 text-sm">
            <div class="flex justify-between gap-3">
                <dt class="text-gray-600 dark:text-gray-400">Balance below zero</dt>
                <dd class="font-mono tabular-nums text-gray-900 dark:text-gray-100">{{ $taka($owesUs['from_balance']) }}</dd>
            </div>
            <div class="flex justify-between gap-3">
                <dt class="text-gray-600 dark:text-gray-400">
                    Unpaid bills
                    @if ($overdueBills > 0)
                        <span class="ml-1 rounded-md bg-danger-50 px-1.5 py-0.5 text-xs font-medium text-danger-700 dark:bg-danger-500/10 dark:text-danger-400">{{ $overdueBills }} overdue</span>
                    @endif
                </dt>
                <dd class="font-mono tabular-nums text-gray-900 dark:text-gray-100">{{ $taka($owesUs['unpaid_bills']) }}</dd>
            </div>
        </dl>
    </section>

    {{-- We owe them --}}
    <section class="mt-4 border-t border-gray-100 pt-4 dark:border-white/5" aria-label="We owe them">
        <p class="text-sm font-medium text-gray-600 dark:text-gray-400">We owe them</p>
        <p class="mt-1 font-mono text-2xl font-semibold tracking-tight tabular-nums text-gray-950 dark:text-white">{{ $taka($owedToThem['total']) }}</p>
        <dl class="mt-2 space-y-1 text-sm">
            @foreach ([['On hold (48-hour check)', $owedToThem['on_hold']], ['Ready to withdraw', $owedToThem['ready']], ['Withdrawal requested', $owedToThem['requested']]] as [$label, $amount])
                <div class="flex justify-between gap-3">
                    <dt class="text-gray-600 dark:text-gray-400">{{ $label }}</dt>
                    <dd @class(['font-mono tabular-nums', 'text-gray-900 dark:text-gray-100' => $amount >= 0, 'text-danger-700 dark:text-danger-400' => $amount < 0])>{{ $taka($amount) }}</dd>
                </div>
            @endforeach
        </dl>
    </section>

    @if ($graceEnds)
        <p class="mt-4 border-t border-gray-100 pt-4 text-sm text-gray-600 dark:border-white/5 dark:text-gray-400">
            Grace ends <span class="font-semibold text-warning-700 dark:text-warning-400">{{ $graceEnds }}</span>
        </p>
    @endif

    {{-- Actions: each one shows only when it applies --}}
    <div class="mt-4 flex flex-col gap-2 border-t border-gray-100 pt-4 dark:border-white/5 [&_.fi-btn]:w-full">
        {{ $this->checkSubmittedPaymentAction }}
        {{ $this->markBillPaidAction }}
        {{ $this->payOutAction }}
        {{ $this->rejectPayoutAction }}
        {{ $this->extendGraceAction }}
        {{ $this->sendReminderAction }}
        {{ $this->suspendAction }}
        {{ $this->restoreAction }}
    </div>

    {{-- Notes --}}
    <section class="mt-4 border-t border-gray-100 pt-4 dark:border-white/5" aria-label="Notes">
        <h3 class="text-sm font-semibold text-gray-950 dark:text-white">Notes</h3>
        <ul class="mt-2 space-y-2">
            @forelse ($notes as $note)
                <li class="border-l-2 border-primary-200 bg-gray-50 px-2.5 py-1.5 text-sm dark:border-primary-500/40 dark:bg-white/5">
                    <p class="whitespace-pre-line break-words text-gray-900 dark:text-gray-100">{{ $note->body }}</p>
                    <p class="mt-0.5 text-xs text-gray-500 dark:text-gray-400">
                        {{ $kindLabels[$note->kind] ?? 'Note' }} · {{ $note->author?->name ?? 'System' }} · {{ $note->created_at?->timezone(config('app.display_timezone'))->format('j M, g:i a') }}
                    </p>
                </li>
            @empty
                <li class="text-sm text-gray-500 dark:text-gray-400">No notes yet.</li>
            @endforelse
        </ul>
        <div class="mt-3 [&_.fi-btn]:w-full">
            {{ $this->addNoteAction }}
        </div>
    </section>
</div>

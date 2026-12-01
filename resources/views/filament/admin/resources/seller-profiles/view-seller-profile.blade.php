<x-filament-panels::page>
    @php
        $profile = $this->getRecord();
        $summary = $this->getSummary();
        $taka = fn ($amount) => \App\Services\Formatting\Money::taka($amount);
        $billingStatus = match ($profile->monetization_status) {
            'grace_period' => ['Grace period', 'warning'],
            'payment_due' => ['Payment due', 'warning'],
            'suspended' => ['Suspended', 'danger'],
            default => ['Active', 'success'],
        };
    @endphp

    <div class="-mt-4 flex flex-wrap items-center gap-2">
        <x-filament::badge color="success" icon="heroicon-m-check-badge">KYC approved</x-filament::badge>
        <x-filament::badge :color="$billingStatus[1]">{{ $billingStatus[0] }}</x-filament::badge>
        @if ($profile->is_on_vacation)
            <x-filament::badge color="gray" icon="heroicon-m-pause-circle">On break</x-filament::badge>
        @endif
    </div>

    {{-- Layout B: main column, sticky decision panel on the right. On phones the panel sits between the summary and the tabs. --}}
    <div class="grid grid-cols-1 gap-6 lg:grid-cols-[minmax(0,1fr)_18rem]">
        <div class="min-w-0 space-y-6 lg:col-start-1 lg:row-start-1">
            @include('filament.admin.resources.seller-profiles._status-line', ['status' => $this->getStatusLine()])
            @include('filament.admin.resources.seller-profiles._summary-boxes', ['figures' => $this->getPeriodFigures(), 'summary' => $summary, 'taka' => $taka])
        </div>

        <aside class="lg:sticky lg:top-20 lg:col-start-2 lg:row-span-2 lg:row-start-1 lg:self-start">
            @include('filament.admin.resources.seller-profiles._decision-panel', ['summary' => $summary, 'taka' => $taka])
        </aside>

        <div class="min-w-0 lg:col-start-1 lg:row-start-2">
            {{ $this->content }}
        </div>
    </div>
</x-filament-panels::page>

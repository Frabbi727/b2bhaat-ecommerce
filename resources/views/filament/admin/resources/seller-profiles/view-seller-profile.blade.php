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
            @php $selfDelivery = $this->getSelfDeliveryRecord(); @endphp
            @if ($selfDelivery['delivered'] + $selfDelivery['open'] + $selfDelivery['refusals'] > 0)
                <x-filament::section compact>
                    <x-slot name="heading">Delivers themselves</x-slot>
                    <x-slot name="headerEnd">
                        <x-filament::link :href="\App\Filament\Admin\Resources\SelfDeliveries\SelfDeliveryResource::getUrl('index', ['tab' => 'all'])" size="sm">Self-deliveries</x-filament::link>
                    </x-slot>
                    <dl class="grid grid-cols-2 gap-x-6 gap-y-2 text-sm sm:grid-cols-4">
                        <div><dt class="text-gray-500 dark:text-gray-400">Delivered</dt><dd class="font-semibold tabular-nums">{{ $selfDelivery['delivered'] }}</dd></div>
                        <div><dt class="text-gray-500 dark:text-gray-400">On the way</dt><dd class="font-semibold tabular-nums">{{ $selfDelivery['open'] }}</dd></div>
                        <div><dt class="text-gray-500 dark:text-gray-400">Counted delivered (no answer)</dt><dd class="font-semibold tabular-nums">{{ $selfDelivery['auto_closed'] }}</dd></div>
                        <div><dt class="text-gray-500 dark:text-gray-400">Waiting for your decision</dt><dd @class(['font-semibold tabular-nums', 'text-warning-600 dark:text-warning-400' => $selfDelivery['waiting'] > 0])>{{ $selfDelivery['waiting'] }}</dd></div>
                        <div><dt class="text-gray-500 dark:text-gray-400">"Buyer refused" reports</dt><dd class="font-semibold tabular-nums">{{ $selfDelivery['refusals'] }} <span class="font-normal text-gray-500">({{ $selfDelivery['refusals_approved'] }} approved, {{ $selfDelivery['recent_refusals'] }} in 30 days)</span></dd></div>
                        <div><dt class="text-gray-500 dark:text-gray-400">Buyers said "didn't get it"</dt><dd class="font-semibold tabular-nums">{{ $selfDelivery['not_received'] }}</dd></div>
                    </dl>
                </x-filament::section>
            @endif
        </div>

        <aside class="lg:sticky lg:top-20 lg:col-start-2 lg:row-span-2 lg:row-start-1 lg:self-start">
            @include('filament.admin.resources.seller-profiles._decision-panel', ['summary' => $summary, 'taka' => $taka])
        </aside>

        <div class="min-w-0 lg:col-start-1 lg:row-start-2">
            {{ $this->content }}
        </div>
    </div>
</x-filament-panels::page>

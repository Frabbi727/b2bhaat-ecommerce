<section class="space-y-3" aria-label="Figures for the chosen dates">
    <div class="flex flex-wrap items-center justify-between gap-3">
        <div class="flex flex-wrap gap-1.5" role="group" aria-label="Date range">
            @foreach (\App\Filament\Admin\Resources\SellerProfiles\Pages\ViewSellerProfile::RANGE_PRESETS as $preset => $label)
                <button
                    type="button"
                    wire:click="$set('rangePreset', '{{ $preset }}')"
                    aria-pressed="{{ $this->rangePreset === $preset ? 'true' : 'false' }}"
                    @class([
                        'rounded-lg border px-2.5 py-1 text-sm font-medium transition',
                        'border-primary-300 bg-primary-50 text-primary-700 dark:border-primary-500/40 dark:bg-primary-500/10 dark:text-primary-300' => $this->rangePreset === $preset,
                        'border-gray-200 bg-white text-gray-700 hover:bg-gray-50 dark:border-white/10 dark:bg-gray-900 dark:text-gray-300 dark:hover:bg-white/5' => $this->rangePreset !== $preset,
                    ])
                >{{ $label }}</button>
            @endforeach
        </div>
        <span class="text-sm text-gray-500 dark:text-gray-400">{{ $this->rangeLabel() }}</span>
    </div>

    @if ($this->rangePreset === 'custom')
        <div class="flex flex-wrap items-end gap-3">
            <label class="block">
                <span class="mb-1 block text-xs font-medium text-gray-500 dark:text-gray-400">From</span>
                <x-filament::input.wrapper>
                    <x-filament::input type="date" wire:model.live.debounce.500ms="from" />
                </x-filament::input.wrapper>
            </label>
            <label class="block">
                <span class="mb-1 block text-xs font-medium text-gray-500 dark:text-gray-400">To</span>
                <x-filament::input.wrapper>
                    <x-filament::input type="date" wire:model.live.debounce.500ms="to" />
                </x-filament::input.wrapper>
            </label>
        </div>
    @endif

    <div class="grid grid-cols-1 gap-4 sm:grid-cols-3">
        <div class="rounded-xl border border-gray-200 bg-white p-4 dark:border-white/10 dark:bg-gray-900">
            <p class="text-sm font-medium text-gray-600 dark:text-gray-400">Orders</p>
            <p class="mt-1 font-mono text-2xl font-semibold tracking-tight tabular-nums text-gray-950 dark:text-white">{{ number_format($figures['orders_count']) }}</p>
            <p class="mt-1 font-mono text-sm tabular-nums text-gray-600 dark:text-gray-400">{{ $taka($figures['orders_value']) }}</p>
        </div>

        <div class="rounded-xl border border-gray-200 bg-white p-4 dark:border-white/10 dark:bg-gray-900">
            <p class="text-sm font-medium text-gray-600 dark:text-gray-400">Our commission</p>
            <p class="mt-1 font-mono text-2xl font-semibold tracking-tight tabular-nums text-gray-950 dark:text-white">{{ $taka($figures['commission_net']) }}</p>
            <dl class="mt-3 space-y-1.5 border-t border-gray-100 pt-3 text-sm dark:border-white/5">
                <div class="flex justify-between gap-3">
                    <dt class="text-gray-600 dark:text-gray-400">Received</dt>
                    <dd class="font-mono tabular-nums text-gray-900 dark:text-gray-100">{{ $taka($figures['commission_received']) }}</dd>
                </div>
                <div class="flex justify-between gap-3">
                    <dt class="text-gray-600 dark:text-gray-400">Still owed</dt>
                    <dd @class([
                        'font-mono tabular-nums',
                        'text-gray-900 dark:text-gray-100' => $figures['commission_owed'] <= 0,
                        'text-warning-700 dark:text-warning-400' => $figures['commission_owed'] > 0,
                    ])>{{ $taka($figures['commission_owed']) }}</dd>
                </div>
            </dl>
        </div>

        <div class="rounded-xl border border-gray-200 bg-white p-4 dark:border-white/10 dark:bg-gray-900">
            <p class="text-sm font-medium text-gray-600 dark:text-gray-400">Paid to them</p>
            <p class="mt-1 font-mono text-2xl font-semibold tracking-tight tabular-nums text-gray-950 dark:text-white">{{ $taka($figures['paid_to_them']) }}</p>
            <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">
                Last payout:
                <span class="font-mono tabular-nums text-gray-900 dark:text-gray-100">{{ $summary['paid_to_them']['last_amount'] !== null ? $taka($summary['paid_to_them']['last_amount']).', '.$summary['paid_to_them']['last_date'] : 'none yet' }}</span>
            </p>
        </div>
    </div>
</section>

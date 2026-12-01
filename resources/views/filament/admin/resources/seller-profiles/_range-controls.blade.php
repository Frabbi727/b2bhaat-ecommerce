{{-- Date range for the non-table tabs; binds to HasDateRange on the tab component. --}}
<div class="flex flex-wrap items-end gap-3">
    <label class="grid gap-1 text-sm">
        <span class="font-medium text-gray-700 dark:text-gray-300">Dates</span>
        <x-filament::input.wrapper>
            <x-filament::input.select wire:model.live="preset">
                @foreach (\App\Filament\Admin\Support\DateRangeFilter::PRESETS as $value => $label)
                    <option value="{{ $value }}">{{ $label }}</option>
                @endforeach
            </x-filament::input.select>
        </x-filament::input.wrapper>
    </label>
    @if ($this->preset === 'custom')
        <label class="grid gap-1 text-sm">
            <span class="font-medium text-gray-700 dark:text-gray-300">From</span>
            <x-filament::input.wrapper>
                <x-filament::input type="date" wire:model.live.debounce.500ms="from" />
            </x-filament::input.wrapper>
        </label>
        <label class="grid gap-1 text-sm">
            <span class="font-medium text-gray-700 dark:text-gray-300">To</span>
            <x-filament::input.wrapper>
                <x-filament::input type="date" wire:model.live.debounce.500ms="to" />
            </x-filament::input.wrapper>
        </label>
    @endif
    <p class="pb-2 text-sm text-gray-500 dark:text-gray-400">{{ $this->rangeLabel() }}</p>
</div>

@php
    $timeline = $this->timeline();
    $hasMore = count($timeline) > $this->shownRows();
    $timeline = array_slice($timeline, 0, $this->shownRows());
    $taka = fn ($amount) => \App\Services\Formatting\Money::taka($amount);
@endphp

<div class="space-y-4">
    <div class="flex flex-wrap items-end gap-3">
        @include('filament.admin.resources.seller-profiles._range-controls')
        <label class="grid gap-1 text-sm">
            <span class="font-medium text-gray-700 dark:text-gray-300">What happened</span>
            <x-filament::input.wrapper>
                <x-filament::input.select wire:model.live="event">
                    <option value="">All events</option>
                    @foreach ($this::eventOptions() as $value => $label)
                        <option value="{{ $value }}">{{ $label }}</option>
                    @endforeach
                </x-filament::input.select>
            </x-filament::input.wrapper>
        </label>
    </div>

    <p class="text-sm text-gray-500 dark:text-gray-400">Newest first. "Balance after" is on hold + ready + requested; below zero means they owe us.</p>

    @include('filament.admin.resources.seller-profiles._money-timeline-table', [
        'timeline' => $timeline,
        'taka' => $taka,
        'entryUrl' => fn (int $id): string => $this->entryUrl($id),
        'emptyText' => 'No money movements in these dates.',
    ])

    @if ($hasMore && $this->canShowOlder())
        <x-filament::button color="gray" size="sm" wire:click="showOlder">Show older</x-filament::button>
    @elseif ($hasMore)
        <p class="text-sm text-gray-500 dark:text-gray-400">Showing the newest {{ $this->shownRows() }} movements. Choose earlier dates to see older ones.</p>
    @endif
</div>

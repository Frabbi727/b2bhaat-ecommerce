@props([
    'endsAt' => null,
    'startsAt' => null,
    'label' => null,
])

@php
    $target = $endsAt ?? $startsAt;
    if ($target instanceof \Carbon\CarbonInterface) {
        $targetMs = $target->getTimestampMs();
    } elseif ($target) {
        $targetMs = \Illuminate\Support\Carbon::parse($target)->getTimestampMs();
    } else {
        $targetMs = null;
    }
    $serverNowMs = now()->getTimestampMs();
    $displayLabel = $label ?? ($endsAt ? 'Ends in:' : 'Starts in:');
@endphp

@if ($targetMs)
<div
    data-target-at="{{ $targetMs }}"
    @if ($endsAt) data-ends-at="{{ $targetMs }}" @endif
    @if ($startsAt) data-starts-at="{{ $targetMs }}" @endif
    data-server-now="{{ $serverNowMs }}"
    x-data="{
        target: {{ $targetMs }},
        serverNow: {{ $serverNowMs }},
        offset: 0,
        days: 0,
        hours: 0,
        minutes: 0,
        seconds: 0,
        refreshed: false,
        timer: null,
        init() {
            this.offset = this.serverNow - Date.now();
            this.tick();
            this.timer = setInterval(() => this.tick(), 1000);
        },
        destroy() {
            clearInterval(this.timer);
        },
        get spoken() {
            const parts = [];
            if (this.days) parts.push(this.days + (this.days === 1 ? ' day' : ' days'));
            parts.push(this.hours + ' hours', this.minutes + ' minutes');
            return parts.join(', ');
        },
        tick() {
            const now = Date.now() + this.offset;
            const diffSeconds = Math.max(0, Math.floor((this.target - now) / 1000));
            this.days = Math.floor(diffSeconds / 86400);
            this.hours = Math.floor((diffSeconds % 86400) / 3600);
            this.minutes = Math.floor((diffSeconds % 3600) / 60);
            this.seconds = diffSeconds % 60;

            if (diffSeconds === 0 && !this.refreshed) {
                this.refreshed = true;
                if (typeof $wire !== 'undefined' && $wire.$refresh) {
                    $wire.$refresh();
                }
            }
        }
    }"
    role="timer"
    :aria-label="@js($displayLabel) + ' ' + spoken"
    class="inline-flex items-center gap-1 self-start sm:self-auto text-white"
>
    <span class="text-[0.8125rem] font-semibold mr-1.5 opacity-85" aria-hidden="true">{{ $displayLabel }}</span>
    <template x-if="days > 0">
        <span class="grid place-items-center h-9 min-w-9 px-1.5 rounded-md bg-white/12 ring-1 ring-white/25 denomination text-[0.9375rem]" aria-hidden="true"><span x-text="days + 'd'"></span></span>
    </template>
    <span aria-hidden="true" class="grid place-items-center h-9 w-9 rounded-md bg-white/12 ring-1 ring-white/25 denomination text-[0.9375rem]" x-text="String(hours).padStart(2, '0')">00</span>
    <span class="font-bold opacity-60" aria-hidden="true">:</span>
    <span aria-hidden="true" class="grid place-items-center h-9 w-9 rounded-md bg-white/12 ring-1 ring-white/25 denomination text-[0.9375rem]" x-text="String(minutes).padStart(2, '0')">00</span>
    <span class="font-bold opacity-60" aria-hidden="true">:</span>
    <span aria-hidden="true" class="grid place-items-center h-9 w-9 rounded-md bg-white text-deal-800 denomination text-[0.9375rem]" x-text="String(seconds).padStart(2, '0')">00</span>
</div>
@endif

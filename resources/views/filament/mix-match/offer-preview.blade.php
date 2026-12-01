{{-- Detailed Mix & Match offer preview: schedule, rules, discount steps, and exact taka (৳) prices & savings.
     Expects $preview from App\Services\Promotions\MixMatchPreview. --}}
@php
    use App\Services\Formatting\Money;
@endphp

<div class="space-y-5">
    {{-- Offer identity & current switch --}}
    <div class="flex flex-wrap items-start justify-between gap-3 border-b border-gray-200 pb-4 dark:border-white/10">
        <div class="min-w-0 flex-1">
            <h3 class="text-base font-semibold text-gray-950 dark:text-white">{{ $preview['name'] }}</h3>
            @if (filled($preview['description']))
                <p class="mt-1 text-sm text-gray-600 dark:text-gray-300">{{ $preview['description'] }}</p>
            @endif
            <p class="mt-1.5 flex items-center gap-1.5 text-xs text-gray-600 dark:text-gray-400">
                <x-filament::icon icon="heroicon-o-clock" class="size-4 shrink-0 text-gray-400 dark:text-gray-500" />
                <span>{{ $preview['timingNote'] }}</span>
            </p>
        </div>

        <x-filament::badge :color="$preview['isActive'] ? 'success' : 'gray'" size="sm">
            {{ $preview['isActive'] ? 'Switch: On' : 'Switch: Off' }}
        </x-filament::badge>
    </div>

    {{-- Warnings if any --}}
    @if ($preview['scheduleWarning'] || $preview['tierWarning'])
        <div class="space-y-2">
            @if ($preview['scheduleWarning'])
                <div class="flex items-start gap-2.5 rounded-lg border border-danger-200 bg-danger-50 p-3 text-xs text-danger-800 dark:border-danger-500/30 dark:bg-danger-500/10 dark:text-danger-200">
                    <x-filament::icon icon="heroicon-o-exclamation-triangle" class="mt-0.5 size-4 shrink-0 text-danger-600 dark:text-danger-400" />
                    <span>{{ $preview['scheduleWarning'] }}</span>
                </div>
            @endif
            @if ($preview['tierWarning'])
                <div class="flex items-start gap-2.5 rounded-lg border border-warning-200 bg-warning-50 p-3 text-xs text-warning-800 dark:border-warning-500/30 dark:bg-warning-500/10 dark:text-warning-200">
                    <x-filament::icon icon="heroicon-o-exclamation-triangle" class="mt-0.5 size-4 shrink-0 text-warning-600 dark:text-warning-400" />
                    <span>{{ $preview['tierWarning'] }}</span>
                </div>
            @endif
        </div>
    @endif

    {{-- When & What it covers --}}
    <dl class="grid grid-cols-1 gap-4 rounded-xl border border-gray-200 bg-gray-50 p-4 text-sm sm:grid-cols-2 dark:border-white/10 dark:bg-white/5">
        <div>
            <dt class="text-xs font-medium text-gray-500 dark:text-gray-400">Covers</dt>
            <dd class="mt-1 font-semibold text-gray-950 dark:text-white">{{ $preview['scopeLabel'] }}</dd>
            @if ($preview['hasScope'])
                <dd class="mt-0.5 text-xs text-gray-600 tabular-nums dark:text-gray-400">
                    {{ number_format($preview['eligibleCount']) }} {{ $preview['eligibleCount'] === 1 ? 'sellable product' : 'sellable products' }}
                    @if ($preview['hiddenCount'] > 0)
                        ({{ number_format($preview['hiddenCount']) }} not sellable yet)
                    @endif
                </dd>
            @endif
        </div>

        <div>
            <dt class="text-xs font-medium text-gray-500 dark:text-gray-400">Schedule</dt>
            <dd class="mt-1 text-xs text-gray-950 tabular-nums dark:text-white">
                <span class="text-gray-500 dark:text-gray-400">Starts:</span>
                <span class="font-medium">{{ $preview['startsAt'] }}</span>
            </dd>
            <dd class="mt-0.5 text-xs text-gray-950 tabular-nums dark:text-white">
                <span class="text-gray-500 dark:text-gray-400">Ends:</span>
                <span class="font-medium">{{ $preview['endsAt'] }}</span>
            </dd>
        </div>
    </dl>

    {{-- Discount steps --}}
    @if ($preview['hasTiers'])
        <div>
            <div class="flex flex-wrap items-baseline justify-between gap-2">
                <h4 class="text-sm font-semibold text-gray-950 dark:text-white">Discount steps</h4>
                <span class="text-xs text-gray-500 dark:text-gray-400">Applies to all mixed items in cart</span>
            </div>

            <div class="mt-2.5 grid grid-cols-1 gap-2 sm:grid-cols-2">
                @foreach ($preview['tiers'] as $tier)
                    <div class="flex items-center justify-between rounded-lg border border-gray-200 bg-gray-50 px-3.5 py-2.5 dark:border-white/10 dark:bg-white/5">
                        <span class="text-sm font-medium text-gray-950 tabular-nums dark:text-white">{{ $tier['range_label'] }}</span>
                        <x-filament::badge color="success" size="sm">
                            <span class="tabular-nums">{{ $tier['percent_label'] }} off</span>
                        </x-filament::badge>
                    </div>
                @endforeach
            </div>
        </div>
    @endif

    {{-- Product-by-product taka breakdown --}}
    <div>
        <h4 class="text-sm font-semibold text-gray-950 dark:text-white">Price &amp; savings breakdown</h4>

        @if (! $preview['hasScope'] || ! $preview['hasTiers'])
            <div class="mt-2.5 rounded-xl border border-dashed border-gray-300 p-4 text-center text-sm text-gray-600 dark:border-white/15 dark:text-gray-400">
                Choose the products and add at least one discount step to see exact taka (৳) prices and buyer savings.
            </div>
        @elseif ($preview['products'] === [])
            <div class="mt-2.5 rounded-xl border border-danger-200 bg-danger-50 p-4 text-sm text-danger-800 dark:border-danger-500/30 dark:bg-danger-500/10 dark:text-danger-200">
                None of your currently sellable products match this selection yet. Make sure the products are active and approved.
            </div>
        @else
            <ul class="mt-2.5 divide-y divide-gray-200 overflow-hidden rounded-xl border border-gray-200 bg-gray-50/50 dark:divide-white/10 dark:border-white/10 dark:bg-white/[0.02]">
                @foreach ($preview['products'] as $product)
                    <li class="p-4">
                        {{-- Product header --}}
                        <div class="flex items-start gap-3">
                            @if ($product['image_url'])
                                <img src="{{ $product['image_url'] }}" alt="" loading="lazy" class="size-10 shrink-0 rounded-lg bg-gray-100 object-cover ring-1 ring-gray-950/5 dark:bg-white/5 dark:ring-white/10" />
                            @else
                                <div class="flex size-10 shrink-0 items-center justify-center rounded-lg bg-gray-100 text-gray-400 dark:bg-white/5 dark:text-gray-500">
                                    <x-filament::icon icon="heroicon-o-photo" class="size-5" />
                                </div>
                            @endif

                            <div class="min-w-0 flex-1">
                                <div class="flex flex-wrap items-baseline justify-between gap-2">
                                    <p class="truncate text-sm font-semibold text-gray-950 dark:text-white">{{ $product['title'] }}</p>
                                    <span class="text-xs font-medium text-gray-500 dark:text-gray-400">{{ $product['channel_label'] }}</span>
                                </div>
                                <p class="mt-0.5 text-xs text-gray-600 tabular-nums dark:text-gray-300">
                                    Normal price:
                                    <span class="font-semibold text-gray-950 dark:text-white">{{ Money::taka($product['base_price']) }}</span>
                                    <span class="text-gray-500 dark:text-gray-400">/ {{ $product['unit_symbol'] }}</span>
                                </p>
                            </div>
                        </div>

                        {{-- Aligned tier table --}}
                        <div class="mt-3 divide-y divide-gray-200/70 rounded-lg border border-gray-200/80 bg-white/70 dark:divide-white/5 dark:border-white/10 dark:bg-white/[0.03]">
                            @foreach ($product['tier_prices'] as $tierPrice)
                                <div class="grid grid-cols-2 items-center gap-x-3 gap-y-1 px-3 py-2 text-xs tabular-nums sm:grid-cols-[1fr_auto_auto]">
                                    <div class="col-span-2 flex items-center gap-2 sm:col-span-1">
                                        <span class="font-semibold text-gray-950 dark:text-white">{{ $tierPrice['range_label'] }}</span>
                                        <span class="rounded bg-gray-100 px-1.5 py-0.5 text-[11px] font-medium text-gray-600 dark:bg-white/10 dark:text-gray-300">
                                            {{ $tierPrice['percent_label'] }} off
                                        </span>
                                    </div>

                                    <div class="text-start sm:text-end">
                                        <p class="font-semibold text-success-700 dark:text-success-400">
                                            {{ Money::taka($tierPrice['unit_price']) }}
                                            <span class="font-normal text-gray-500 dark:text-gray-400">/ {{ $product['unit_symbol'] }}</span>
                                        </p>
                                        <p class="text-[11px] text-gray-500 dark:text-gray-400">
                                            {{ $tierPrice['min_quantity'] }} {{ $product['unit_symbol'] }}:
                                            <span class="font-medium text-gray-950 dark:text-white">{{ Money::taka($tierPrice['bundle_total']) }}</span>
                                        </p>
                                    </div>

                                    <div class="text-end">
                                        <p class="font-semibold text-success-700 dark:text-success-400">
                                            saves {{ Money::taka($tierPrice['bundle_saved']) }}
                                        </p>
                                        <p class="text-[11px] text-gray-500 dark:text-gray-400">
                                            -{{ Money::taka($tierPrice['saved_per_unit']) }} / {{ $product['unit_symbol'] }}
                                        </p>
                                    </div>
                                </div>
                            @endforeach
                        </div>
                    </li>
                @endforeach
            </ul>

            @if ($preview['eligibleCount'] > count($preview['products']))
                <p class="mt-2.5 text-xs text-gray-500 tabular-nums dark:text-gray-400">
                    Showing {{ count($preview['products']) }} of {{ number_format($preview['eligibleCount']) }} eligible products.
                    @if (collect($preview['products'])->contains(fn (array $p): bool => $p['channel_label'] === 'Wholesale'))
                        Wholesale examples use the lowest quantity bracket.
                    @endif
                </p>
            @elseif (collect($preview['products'])->contains(fn (array $p): bool => $p['channel_label'] === 'Wholesale'))
                <p class="mt-2.5 text-xs text-gray-500 dark:text-gray-400">
                    Wholesale examples use the lowest quantity bracket.
                </p>
            @endif
        @endif
    </div>
</div>

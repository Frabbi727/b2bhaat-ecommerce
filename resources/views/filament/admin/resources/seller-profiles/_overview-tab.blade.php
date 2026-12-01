@php
    [$from, $to] = $this->resolvedRange();
    $topProducts = $this->topProducts();
    $taka = fn ($amount) => \App\Services\Formatting\Money::taka($amount);
@endphp

<div class="space-y-4">
    @include('filament.admin.resources.seller-profiles._range-controls')

    @livewire(\App\Filament\Admin\Resources\SellerProfiles\Widgets\SellerTrendChart::class, ['sellerId' => $this->sellerId(), 'from' => $from, 'to' => $to], key('seller-trend-'.$this->sellerId().'-'.$from.'-'.$to))

    <section class="rounded-xl border border-gray-200 bg-white dark:border-white/10 dark:bg-gray-900" aria-label="Top products by value">
        <h3 class="border-b border-gray-100 px-4 py-3 text-base font-semibold text-gray-950 dark:border-white/5 dark:text-white">Top products by value</h3>
        <ol class="divide-y divide-gray-100 dark:divide-white/5">
            @forelse ($topProducts as $product)
                <li class="flex items-baseline justify-between gap-4 px-4 py-2.5 text-sm">
                    <span class="min-w-0 text-gray-900 dark:text-gray-100">
                        <span class="mr-2 font-mono text-xs tabular-nums text-gray-500 dark:text-gray-400">{{ $loop->iteration }}</span>{{ $product['title'] }}
                        <span class="block pl-5 text-xs text-gray-500 dark:text-gray-400">{{ number_format($product['quantity']) }} {{ $product['quantity'] === 1 ? 'piece' : 'pieces' }}</span>
                    </span>
                    <span class="shrink-0 font-mono tabular-nums text-gray-900 dark:text-gray-100">{{ $taka($product['value']) }}</span>
                </li>
            @empty
                <li class="px-4 py-3 text-sm text-gray-500 dark:text-gray-400">No orders in these dates.</li>
            @endforelse
        </ol>
    </section>
</div>

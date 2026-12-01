@php
    use App\Services\Formatting\Money;
    use App\Services\Promotions\MixMatchPricing;
@endphp

<div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 py-8 space-y-8">
    <div>
        <nav class="flex items-center gap-2 text-xs text-slate-500 mb-3" aria-label="Breadcrumb">
            <a href="{{ route('catalog.index') }}" class="hover:text-indigo-600">Home</a>
            <span aria-hidden="true">/</span>
            <span class="text-slate-800 font-semibold">Mix &amp; Match</span>
        </nav>
        <h1 class="text-2xl sm:text-3xl font-black text-slate-900 tracking-tight">Mix &amp; Match Bundles</h1>
        <p class="text-sm text-slate-600 mt-1">Pick any combination of products inside an offer to reach the quantity target and unlock the discount on every item.</p>
    </div>

    @if ($offers->isEmpty())
        <div class="rounded-2xl border border-slate-200 bg-white p-10 text-center space-y-3">
            <p class="text-base font-bold text-slate-900">No Mix &amp; Match offers are live right now</p>
            <p class="text-sm text-slate-600">Check back soon or browse all products on B2B Haat.</p>
            <div class="pt-2">
                <a href="{{ route('catalog.index') }}" class="inline-flex items-center h-10 px-5 rounded-xl bg-slate-900 text-white text-sm font-bold hover:bg-indigo-600 transition">
                    Browse all products
                </a>
            </div>
        </div>
    @else
        <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-5">
            @foreach ($offers as $entry)
                @php
                    /** @var \App\Models\MixMatchOffer $offer */
                    $offer = $entry['offer'];
                    $totalProducts = $entry['totalProducts'];
                    $previewProducts = $entry['previewProducts'];
                    $sellerName = $offer->seller?->sellerProfile?->store_name ?? $offer->seller?->name ?? 'Seller';
                    $cartGroup = $cartGroupsByOffer->get($offer->id);
                    $maxPercent = MixMatchPricing::formatPercent((float) $offer->tiers->max('discount_percent'));
                @endphp
                <article wire:key="mix-match-card-{{ $offer->id }}" class="flex flex-col justify-between rounded-2xl border border-slate-200 bg-white p-5 transition hover:border-indigo-300 hover:shadow-lg hover:shadow-slate-900/5">
                    <div class="space-y-4">
                        <div class="flex items-start justify-between gap-3">
                            <div class="min-w-0">
                                <div class="flex flex-wrap items-center gap-2">
                                    <span class="px-2 py-0.5 rounded bg-indigo-600 text-white text-[10px] font-bold">Mix &amp; Match</span>
                                    <span class="text-xs font-semibold text-emerald-700 tabular-nums">Up to {{ $maxPercent }}% off</span>
                                </div>
                                <h2 class="mt-2 text-lg font-extrabold text-slate-900 leading-snug">{{ $offer->name }}</h2>
                                <p class="mt-0.5 text-xs font-medium text-slate-500">by {{ $sellerName }} · {{ number_format($totalProducts) }} {{ $totalProducts === 1 ? 'product' : 'products' }}</p>
                            </div>

                            @if ($cartGroup)
                                <span class="shrink-0 px-2.5 py-1 rounded-full bg-indigo-50 border border-indigo-200 text-indigo-700 text-xs font-bold tabular-nums">
                                    {{ $cartGroup['quantity'] }} in cart
                                </span>
                            @endif
                        </div>

                        @if (filled($offer->description))
                            <p class="text-xs text-slate-600 line-clamp-2">{{ $offer->description }}</p>
                        @endif

                        {{-- Tier steps --}}
                        <div class="flex flex-wrap gap-1.5">
                            @foreach ($offer->tiers as $tier)
                                <span class="px-2.5 py-1 rounded-lg bg-slate-50 border border-slate-200 text-xs font-bold text-slate-800 tabular-nums">
                                    {{ $tier->min_quantity }}+ pcs: {{ MixMatchPricing::formatPercent((float) $tier->discount_percent) }}% off
                                </span>
                            @endforeach
                        </div>

                        {{-- Product thumbnails --}}
                        <div class="grid grid-cols-4 gap-2 pt-1">
                            @foreach ($previewProducts as $product)
                                <div class="aspect-square rounded-xl overflow-hidden bg-slate-100 border border-slate-200/70">
                                    <img
                                        src="{{ $product->primaryImage?->public_url ?? 'https://images.unsplash.com/photo-1522337360788-8b13dee7a37e?w=300' }}"
                                        alt="{{ $product->title }}"
                                        class="w-full h-full object-cover"
                                        loading="lazy"
                                    />
                                </div>
                            @endforeach
                        </div>
                    </div>

                    <div class="mt-5 pt-4 border-t border-slate-100 flex items-center justify-between gap-3">
                        @if ($cartGroup && $cartGroup['saving'] > 0)
                            <span class="text-xs font-bold text-emerald-700 tabular-nums">Saving {{ Money::taka($cartGroup['saving']) }}</span>
                        @elseif ($cartGroup && $cartGroup['next_min_quantity'])
                            <span class="text-xs font-semibold text-indigo-700 tabular-nums">{{ $cartGroup['units_to_next'] }} more for {{ MixMatchPricing::formatPercent($cartGroup['next_percent']) }}% off</span>
                        @else
                            <span class="text-xs text-slate-500">Mix any items together</span>
                        @endif

                        <a
                            href="{{ route('mix-match.show', $offer) }}"
                            class="inline-flex items-center gap-1.5 h-9 px-4 rounded-xl bg-indigo-600 text-white text-xs font-bold hover:bg-indigo-700 transition shrink-0"
                        >
                            Open &amp; mix items
                            <span aria-hidden="true">&rarr;</span>
                        </a>
                    </div>
                </article>
            @endforeach
        </div>
    @endif
</div>

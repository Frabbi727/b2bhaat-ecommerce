@php
    use App\Services\Formatting\Money;
    use App\Services\Promotions\MixMatchPricing;

    $sellerName = $offer->seller?->sellerProfile?->store_name ?? $offer->seller?->name ?? 'Seller';
    $cartQty = (int) ($cartGroup['quantity'] ?? 0);
    $cartSaving = (float) ($cartGroup['saving'] ?? 0);
    $nextMin = $cartGroup['next_min_quantity'] ?? ($offer->tiers->first()?->min_quantity);
    $nextPercent = $cartGroup['next_percent'] ?? ($offer->tiers->first()?->discount_percent);
    $unitsToNext = $cartGroup['units_to_next'] ?? ($nextMin ? max(0, $nextMin - $cartQty) : 0);
    $progress = $nextMin ? min(100, (int) round(100 * $cartQty / $nextMin)) : 100;
@endphp

<div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 py-6 sm:py-8 space-y-6">
    <div>
        <nav class="flex items-center gap-2 text-xs text-slate-500 mb-3" aria-label="Breadcrumb">
            <a href="{{ route('catalog.index') }}" class="hover:text-indigo-600">Home</a>
            <span aria-hidden="true">/</span>
            <a href="{{ route('mix-match.index') }}" class="hover:text-indigo-600">Mix &amp; Match</a>
            <span aria-hidden="true">/</span>
            <span class="text-slate-800 font-semibold truncate">{{ $offer->name }}</span>
        </nav>

        {{-- Offer header + Sticky live progress bar --}}
        <div class="sticky top-16 z-20 rounded-2xl border border-indigo-200 bg-white/95 backdrop-blur-md p-4 sm:p-5 shadow-sm space-y-4">
            <div class="flex flex-wrap items-start justify-between gap-4">
                <div class="min-w-0 flex-1">
                    <div class="flex flex-wrap items-center gap-2">
                        <span class="px-2 py-0.5 rounded bg-indigo-600 text-white text-[11px] font-bold">Mix &amp; Match</span>
                        <h1 class="text-xl sm:text-2xl font-black text-slate-900 tracking-tight">{{ $offer->name }}</h1>
                        <span class="text-xs font-medium text-slate-500">by {{ $sellerName }}</span>
                    </div>
                    @if (filled($offer->description))
                        <p class="mt-1 text-xs sm:text-sm text-slate-600">{{ $offer->description }}</p>
                    @else
                        <p class="mt-1 text-xs sm:text-sm text-slate-600">Add any combination of items below. All units combine toward the discount steps.</p>
                    @endif
                </div>

                <div class="flex flex-wrap items-center gap-1.5">
                    @foreach ($offer->tiers as $tier)
                        @php
                            $isUnlocked = $activePercent > 0 && (float) $tier->discount_percent <= $activePercent;
                        @endphp
                        <span @class([
                            'px-2.5 py-1 rounded-lg border text-xs font-bold tabular-nums',
                            'bg-emerald-50 border-emerald-200 text-emerald-800' => $isUnlocked,
                            'bg-slate-50 border-slate-200 text-slate-800' => ! $isUnlocked,
                        ])>
                            {{ $tier->min_quantity }}+ pcs: {{ MixMatchPricing::formatPercent((float) $tier->discount_percent) }}% off
                        </span>
                    @endforeach
                </div>
            </div>

            {{-- Live progress bar --}}
            <div class="pt-3 border-t border-slate-100 flex flex-wrap items-center justify-between gap-4">
                <div class="flex-1 min-w-[220px] space-y-1.5">
                    <div class="w-full bg-slate-100 rounded-full h-2.5 overflow-hidden" role="meter" aria-label="Mix & Match progress" aria-valuemin="0" aria-valuemax="100" aria-valuenow="{{ $progress }}">
                        <div class="h-2.5 rounded-full transition-all duration-500 {{ $nextMin && $unitsToNext > 0 ? 'bg-indigo-600' : 'bg-emerald-500' }}" style="width: {{ $progress }}%"></div>
                    </div>

                    <div class="flex flex-wrap items-center gap-x-3 gap-y-1 text-xs tabular-nums">
                        <span class="font-bold text-slate-900">In your mix: {{ $cartQty }} {{ $cartQty === 1 ? 'pc' : 'pcs' }}</span>

                        @if ($cartQty > 0 && $activePercent > 0)
                            <span class="font-bold text-emerald-700">{{ MixMatchPricing::formatPercent($activePercent) }}% off active · You save {{ Money::taka($cartSaving) }}</span>
                        @endif

                        @if ($nextMin && $unitsToNext > 0)
                            <span class="font-semibold text-indigo-700">
                                Add {{ $unitsToNext }} more to unlock {{ MixMatchPricing::formatPercent((float) $nextPercent) }}% off
                            </span>
                        @elseif ($cartQty > 0)
                            <span class="font-semibold text-emerald-700">Top discount unlocked</span>
                        @endif
                    </div>
                </div>

                @if ($cartQty > 0)
                    <a href="{{ route('cart.index') }}" class="inline-flex items-center gap-1.5 h-9 px-4 rounded-xl bg-slate-900 text-white text-xs font-bold hover:bg-indigo-600 transition shrink-0">
                        View cart ({{ $cartQty }})
                        <span aria-hidden="true">&rarr;</span>
                    </a>
                @endif
            </div>
        </div>
    </div>

    @if ($feedbackMessage)
        <div class="rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-xs font-semibold text-emerald-800 flex items-center justify-between gap-3">
            <span>{{ $feedbackMessage }}</span>
            <a href="{{ route('cart.index') }}" class="font-bold text-emerald-900 underline underline-offset-2">Go to cart</a>
        </div>
    @endif

    @if ($errorMessage)
        <div class="rounded-xl border border-rose-200 bg-rose-50 px-4 py-3 text-xs font-semibold text-rose-800">
            {{ $errorMessage }}
        </div>
    @endif

    @if ($products->isEmpty())
        <div class="rounded-2xl border border-slate-200 bg-white p-10 text-center space-y-3">
            <p class="text-base font-bold text-slate-900">No products available in this offer right now</p>
            <a href="{{ route('mix-match.index') }}" class="inline-flex items-center h-9 px-4 rounded-xl bg-slate-900 text-white text-xs font-bold hover:bg-indigo-600 transition">
                Back to Mix &amp; Match offers
            </a>
        </div>
    @else
        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4 gap-4">
            @foreach ($products as $product)
                @php
                    $imageUrl = $product->primaryImage?->public_url ?? 'https://images.unsplash.com/photo-1522337360788-8b13dee7a37e?w=500';
                    $basePrice = (float) ($product->retailPrice?->unit_price ?? $product->wholesalePrice?->unit_price ?? $product->regular_price ?? 0);
                    $discountedPrice = $previewPercent > 0 ? $pricing->discountedPrice($basePrice, $previewPercent) : $basePrice;
                    $unitSymbol = $product->unit?->symbol ?? 'pc';
                    $hasMultipleOptions = $product->has_variations && $product->variations->count() > 1;
                    $inCartForProduct = $cartQuantitiesByProduct[$product->id] ?? 0;
                    $qtyValue = max(1, (int) ($quantities[$product->id] ?? 1));
                @endphp

                <article wire:key="mix-product-{{ $product->id }}" class="flex flex-col justify-between rounded-2xl border border-slate-200 bg-white p-4 transition hover:border-indigo-300 hover:shadow-md">
                    <div>
                        <div class="relative aspect-square rounded-xl overflow-hidden bg-slate-100">
                            <a href="{{ route('catalog.show', $product->slug) }}">
                                <img src="{{ $imageUrl }}" alt="{{ $product->title }}" class="w-full h-full object-cover" loading="lazy" />
                            </a>

                            @if ($inCartForProduct > 0)
                                <span class="absolute top-2 right-2 px-2 py-0.5 rounded-full bg-indigo-600 text-white text-[11px] font-bold shadow-sm tabular-nums">
                                    {{ $inCartForProduct }} in cart
                                </span>
                            @endif
                        </div>

                        <div class="mt-3 space-y-1.5">
                            <h2 class="text-sm font-bold text-slate-900 leading-snug line-clamp-2">
                                <a href="{{ route('catalog.show', $product->slug) }}" class="hover:text-indigo-600 transition">
                                    {{ $product->title }}
                                </a>
                            </h2>

                            <div class="flex flex-wrap items-baseline gap-x-2 gap-y-0.5 tabular-nums">
                                <span class="text-sm font-black text-emerald-700">{{ Money::taka($discountedPrice) }}</span>
                                @if ($previewPercent > 0 && $discountedPrice < $basePrice)
                                    <span class="text-xs text-slate-400 line-through">{{ Money::taka($basePrice) }}</span>
                                    <span class="text-[11px] font-semibold text-indigo-700">
                                        at {{ MixMatchPricing::formatPercent($previewPercent) }}% off
                                    </span>
                                @endif
                                <span class="text-[11px] text-slate-500">/ {{ $unitSymbol }}</span>
                            </div>
                        </div>
                    </div>

                    <div class="mt-4 pt-3 border-t border-slate-100">
                        @if ($hasMultipleOptions)
                            <a
                                href="{{ route('catalog.show', $product->slug) }}"
                                class="w-full inline-flex items-center justify-center h-9 px-3 rounded-xl border border-indigo-200 bg-indigo-50 text-indigo-700 text-xs font-bold hover:bg-indigo-100 transition"
                            >
                                Choose options &rarr;
                            </a>
                        @else
                            <div class="flex items-center gap-2">
                                <div class="flex items-center rounded-xl border border-slate-200 bg-slate-50 overflow-hidden shrink-0" role="group" aria-label="Quantity for {{ $product->title }}">
                                    <button
                                        type="button"
                                        wire:click="decrementQuantity({{ $product->id }})"
                                        aria-label="Decrease quantity"
                                        class="grid place-items-center w-8 h-9 text-slate-700 hover:bg-slate-200/70 transition cursor-pointer"
                                    >
                                        &minus;
                                    </button>
                                    <span class="w-8 text-center text-xs font-bold text-slate-900 tabular-nums">{{ $qtyValue }}</span>
                                    <button
                                        type="button"
                                        wire:click="incrementQuantity({{ $product->id }})"
                                        aria-label="Increase quantity"
                                        class="grid place-items-center w-8 h-9 text-slate-700 hover:bg-slate-200/70 transition cursor-pointer"
                                    >
                                        +
                                    </button>
                                </div>

                                <button
                                    type="button"
                                    wire:click="addToMix({{ $product->id }})"
                                    wire:loading.attr="disabled"
                                    wire:target="addToMix({{ $product->id }})"
                                    class="flex-1 inline-flex items-center justify-center h-9 px-3 rounded-xl bg-indigo-600 text-white text-xs font-bold hover:bg-indigo-700 transition cursor-pointer disabled:opacity-60"
                                >
                                    <span wire:loading.remove wire:target="addToMix({{ $product->id }})">Add to mix</span>
                                    <span wire:loading wire:target="addToMix({{ $product->id }})">Adding...</span>
                                </button>
                            </div>
                        @endif
                    </div>
                </article>
            @endforeach
        </div>
    @endif
</div>

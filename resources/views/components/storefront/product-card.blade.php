{{--
    One product, with fixed furniture slots so every row of a grid lines up:
    image, lot line (source + seal), two-line title, denomination price, one note line, actions.
    Place cards inside a `.product-sheet` grid for the ruled-sheet look.
--}}
@props([
    'product',
    'wishlisted' => false,
    'flash' => false,
    'remainingUnits' => null,
    'stockLimit' => null,
    'actions' => true,
    'wholesaleView' => false,
])

@php
    $imageUrl = $product->primaryImage?->public_url ?? 'https://images.unsplash.com/photo-1522337360788-8b13dee7a37e?w=500';
    $alternateImageUrl = $product->relationLoaded('images')
        ? $product->images->first(fn ($image) => $image->public_url !== $imageUrl)?->public_url
        : null;
    $price = $product->effective_selling_price;
    $regularPrice = (float) $product->regular_price;
    $isDiscounted = $product->regular_price && $regularPrice > $price;
    $hasOptions = $product->has_variations && $product->variations->count() > 1;
    $sourceName = $product->brand?->name ?? $product->seller?->sellerProfile?->store_name;
    $isVerifiedSeller = (bool) $product->seller?->sellerProfile?->is_approved;
    $sellsInBothChannels = $product->relationLoaded('salesChannel') && $product->salesChannel?->slug === 'both';
    $productUrl = route('catalog.show', $product->slug);
    $showDealStock = $flash && $remainingUnits !== null;
    $mixMatchBadge = app(\App\Services\Promotions\MixMatchPricing::class)->badgeFor($product);
    $claimedPercent = $showDealStock && $stockLimit ? (int) round(100 * ($stockLimit - $remainingUnits) / max(1, $stockLimit)) : null;
    $isOutOfStock = $product->relationLoaded('variations') && $product->variations->isNotEmpty() && $product->variations->sum('stock_quantity') <= 0;
    $lotNumber = $product->sku ?: $product->model_number;
    $isNew = $product->created_at && $product->created_at->gt(now()->subDays(21));

    $lowestWholesale = $wholesaleView && $product->relationLoaded('prices')
        ? $product->prices
            ->filter(fn ($tier) => $tier->variation_id === null && $tier->salesChannel?->slug === \App\Models\SalesChannel::WHOLESALE && (float) $tier->unit_price > 0)
            ->sortBy('unit_price')
            ->first()
        : null;
@endphp

<article {{ $attributes->class('group/card relative flex flex-col bg-white p-3 sm:p-4 text-ink-900') }}>
    <div class="relative aspect-square rounded-md overflow-hidden bg-ink-50 {{ $isOutOfStock ? 'grayscale-[0.7]' : '' }}">
        <a href="{{ $productUrl }}" tabindex="-1" aria-hidden="true" class="block w-full h-full">
            <img src="{{ $imageUrl }}" alt="" class="w-full h-full object-cover transition duration-700 ease-[var(--ease-out-quint)] {{ $alternateImageUrl ? 'group-hover/card:opacity-0' : 'group-hover/card:scale-[1.045]' }}" loading="lazy"/>
            @if ($alternateImageUrl)
                <img src="{{ $alternateImageUrl }}" alt="" class="absolute inset-0 w-full h-full object-cover opacity-0 transition duration-700 ease-[var(--ease-out-quint)] group-hover/card:opacity-100" loading="lazy"/>
            @endif
        </a>

        <div class="absolute top-2 left-2 flex flex-col items-start gap-1 pointer-events-none">
            @if ($product->discount_percentage)
                <span class="stamp stamp-deal">−{{ $product->discount_percentage }}%</span>
            @endif
            @if ($isOutOfStock)
                <span class="stamp stamp-struck">Out of stock</span>
            @elseif ($isNew && ! $flash)
                <span class="stamp stamp-line">New</span>
            @endif
        </div>

        @if ($mixMatchBadge)
            <span class="absolute bottom-2 left-2 max-w-[calc(100%-1rem)] truncate stamp stamp-brand !font-bold !text-[11px]">{{ $mixMatchBadge }}</span>
        @endif

        @if ($actions)
            <button
                type="button"
                wire:click="toggleWishlist({{ $product->id }})"
                x-data
                @click="$el.animate([{ transform: 'scale(1)' }, { transform: 'scale(1.22)' }, { transform: 'scale(1)' }], { duration: 380, easing: 'cubic-bezier(0.22, 1, 0.36, 1)' })"
                class="absolute top-2 right-2 grid place-items-center w-9 h-9 rounded-full bg-white/95 text-ink-700 hover:text-deal-600 shadow-[0_1px_3px_rgb(15_23_20/0.18)] transition-colors cursor-pointer"
                aria-label="{{ $wishlisted ? 'Remove from saved items' : 'Save for later' }}"
                aria-pressed="{{ $wishlisted ? 'true' : 'false' }}"
            >
                <svg class="w-[1.125rem] h-[1.125rem] {{ $wishlisted ? 'fill-deal-600 text-deal-600' : 'fill-none' }}" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M12 20.25s-7.5-4.6-7.5-10.1A4.15 4.15 0 0112 7.6a4.15 4.15 0 017.5 2.55c0 5.5-7.5 10.1-7.5 10.1z"/></svg>
            </button>

            <button
                type="button"
                wire:click="openQuickView({{ $product->id }})"
                class="absolute pointer-fine:inset-x-2 pointer-fine:bottom-2 pointer-fine:h-9 pointer-fine:translate-y-[calc(100%+0.5rem)] pointer-fine:group-hover/card:translate-y-0 pointer-fine:focus-visible:translate-y-0 pointer-coarse:top-12 pointer-coarse:right-2 pointer-coarse:w-9 pointer-coarse:h-9 pointer-coarse:rounded-full flex items-center justify-center gap-1.5 rounded-md bg-white/95 text-ink-950 text-[0.8125rem] font-bold shadow-[0_1px_3px_rgb(15_23_20/0.18)] transition-transform duration-300 ease-[var(--ease-out-quint)] cursor-pointer"
                aria-label="Quick view: {{ $product->title }}"
            >
                <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M2.5 12S6 5.5 12 5.5 21.5 12 21.5 12 18 18.5 12 18.5 2.5 12 2.5 12z"/><circle cx="12" cy="12" r="2.8"/></svg>
                <span class="pointer-coarse:sr-only">Quick view</span>
            </button>
        @endif
    </div>

    <div class="mt-3 flex items-center gap-1.5 min-w-0 h-5">
        @if ($lotNumber)
            <span class="lot-line !text-ink-800 font-semibold shrink-0">{{ $lotNumber }}</span>
        @endif
        @if ($sourceName)
            <span class="lot-line !text-ink-600 truncate min-w-0">{{ $sourceName }}</span>
        @endif
        @if ($isVerifiedSeller)
            <span class="shrink-0 text-foil-700" title="Verified seller">
                <svg class="w-3.5 h-3.5" viewBox="0 0 20 20" fill="currentColor" role="img" aria-label="Verified seller"><path fill-rule="evenodd" d="M6.27 3.46a3.07 3.07 0 001.74-.73 3.07 3.07 0 013.98 0c.5.43 1.1.68 1.75.73a3.07 3.07 0 012.81 2.81c.05.64.3 1.25.72 1.75a3.07 3.07 0 010 3.98c-.42.5-.67 1.1-.72 1.75a3.07 3.07 0 01-2.81 2.81c-.65.05-1.26.3-1.75.72a3.07 3.07 0 01-3.98 0 3.07 3.07 0 00-1.74-.72 3.07 3.07 0 01-2.82-2.81 3.07 3.07 0 00-.72-1.75 3.07 3.07 0 010-3.98c.42-.5.67-1.1.72-1.75a3.07 3.07 0 012.82-2.81zm7.44 5.25a1 1 0 00-1.42-1.42L9 10.59 7.7 9.3a1 1 0 00-1.4 1.42l2 2a1 1 0 001.4 0l4-4z" clip-rule="evenodd"/></svg>
            </span>
        @endif
        @if ($sellsInBothChannels)
            <span class="ml-auto shrink-0 lot-line !text-brand-700 hidden sm:inline">Retail + bulk</span>
        @endif
    </div>

    <h3 class="mt-1 text-[0.875rem] sm:text-[0.9375rem] font-semibold leading-snug text-ink-950 line-clamp-2 min-h-[2lh] text-pretty">
        <a href="{{ $productUrl }}" class="hover:underline decoration-ink-300 rounded-sm">{{ $product->title }}</a>
    </h3>

    <div class="mt-auto pt-3">
        <div class="flex flex-wrap items-baseline gap-x-2">
            <span class="denomination text-[1.1875rem] sm:text-[1.3125rem] leading-none {{ $flash ? 'text-deal-700' : 'text-ink-950' }}">৳{{ number_format($price, 0) }}</span>
            @if ($isDiscounted)
                <span class="text-xs text-ink-500 line-through tabular-nums">৳{{ number_format($regularPrice, 0) }}</span>
            @endif
        </div>

        <div class="mt-1.5 h-4 flex items-center gap-1 min-w-0 text-[0.75rem] font-semibold">
            @if ($showDealStock)
                <span class="text-deal-700 tabular-nums">{{ $remainingUnits > 0 ? $remainingUnits.' left at this price' : 'Deal sold out' }}</span>
            @elseif ($lowestWholesale)
                <span class="text-brand-700 tabular-nums truncate">Bulk ৳{{ number_format((float) $lowestWholesale->unit_price, 0) }}/pc at {{ $lowestWholesale->min_quantity }}+</span>
            @elseif ($isDiscounted)
                <span class="text-ink-700 tabular-nums">You save ৳{{ number_format($product->savings_amount, 0) }}</span>
            @elseif ($product->displayableWarranty())
                <span class="text-ink-500 font-medium truncate" title="{{ $product->displayableWarranty() }}">{{ $product->displayableWarranty() }}</span>
            @endif
        </div>

        @if ($claimedPercent !== null)
            <div class="mt-2 h-1 bg-deal-100 overflow-hidden" role="meter" aria-label="Deal stock claimed" aria-valuemin="0" aria-valuemax="100" aria-valuenow="{{ $claimedPercent }}">
                <div class="h-full bg-deal-600" style="width: {{ $claimedPercent }}%"></div>
            </div>
        @endif

        @isset($footer)
            <div class="mt-2.5">{{ $footer }}</div>
        @endisset

        @if ($actions)
            <button
                type="button"
                wire:click="quickAddToCart({{ $product->id }})"
                wire:loading.attr="disabled"
                wire:target="quickAddToCart({{ $product->id }})"
                @disabled($isOutOfStock)
                class="btn btn-sm w-full mt-3 {{ $flash ? 'btn-deal' : 'btn-primary' }}"
            >
                <span wire:loading.remove wire:target="quickAddToCart({{ $product->id }})">{{ $isOutOfStock ? 'Out of stock' : ($hasOptions ? 'Choose options' : 'Add to cart') }}</span>
                <span wire:loading wire:target="quickAddToCart({{ $product->id }})" class="inline-flex items-center gap-2">
                    <span class="w-3.5 h-3.5 rounded-full border-2 border-white/40 border-t-white animate-spin" aria-hidden="true"></span>
                    Adding
                </span>
            </button>
        @else
            <a href="{{ $productUrl }}" class="btn btn-sm btn-outline w-full mt-3">View product</a>
        @endif
    </div>
</article>

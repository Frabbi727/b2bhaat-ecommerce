@push('jsonld')
<script type="application/ld+json">
{
  "@@context": "https://schema.org/",
  "@@type": "Product",
  "name": {{ json_encode($product->title) }},
  "image": [{{ json_encode($product->primaryImage?->public_url ?? 'https://images.unsplash.com/photo-1593784991095-a205069470b6?w=1000') }}],
  "description": {{ json_encode($product->short_description ?? $product->title) }},
  "sku": {{ json_encode($product->sku ?? $product->slug) }},
  "mpn": {{ json_encode($product->model_number ?? $product->sku ?? $product->slug) }},
  "brand": {
    "@@type": "Brand",
    "name": {{ json_encode($product->brand?->name ?? 'Haier') }}
  },
  "offers": {
    "@@type": "Offer",
    "url": {{ json_encode(url()->current()) }},
    "priceCurrency": "BDT",
    "price": "{{ number_format($product->effective_selling_price, 2, '.', '') }}",
    "priceValidUntil": "{{ now()->addYear()->format('Y-m-d') }}",
    "itemCondition": "https://schema.org/NewCondition",
    "availability": "https://schema.org/InStock"
  }
}
</script>
@endpush

<div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 pt-5 sm:pt-6 pb-28 lg:pb-10 space-y-12 sm:space-y-16">
    @php
        $galleryImages = $product->images->isNotEmpty()
            ? $product->images->pluck('public_url')->toArray()
            : [$product->primaryImage?->public_url ?? 'https://images.unsplash.com/photo-1593784991095-a205069470b6?w=1000'];
        $currentMainImage = $galleryImages[$activeImageIndex] ?? $galleryImages[0];
        $selectedVariation = $selectedVariationId ? $product->variations->firstWhere('id', $selectedVariationId) : null;
        $stockOnHand = $selectedVariation
            ? (int) $selectedVariation->stock_quantity
            : (int) $product->variations->where('is_active', true)->sum('stock_quantity');
        $isDiscounted = $product->regular_price && (float) $product->regular_price > $product->effective_selling_price;
        $unitSymbol = $product->unit?->symbol;
        $unitFor = fn (int|float|null $count): string => $unitSymbol && (int) $count !== 1 && ! str_ends_with($unitSymbol, 's') ? Str::plural($unitSymbol) : (string) $unitSymbol;
    @endphp

    <div class="space-y-4">
        <!-- Breadcrumb -->
        <nav aria-label="Breadcrumb" class="text-[0.8125rem] text-ink-600">
            <ol class="flex items-center gap-1.5 overflow-x-auto no-scrollbar whitespace-nowrap">
                <li><a href="{{ route('catalog.index') }}" class="hover:text-ink-950 hover:underline">Home</a></li>
                <li aria-hidden="true" class="text-ink-400">/</li>
                <li><a href="{{ route('catalog.index', ['category' => $product->category?->id]) }}" class="hover:text-ink-950 hover:underline">{{ $product->category?->name ?? 'Catalog' }}</a></li>
                @if ($product->brand)
                    <li aria-hidden="true" class="text-ink-400">/</li>
                    <li>{{ $product->brand->name }}</li>
                @endif
                <li aria-hidden="true" class="text-ink-400">/</li>
                <li aria-current="page" class="font-semibold text-ink-900 truncate max-w-[18rem]">{{ $product->title }}</li>
            </ol>
        </nav>

        {{-- Shown to the shopper as a toast (see the storefront layout); kept here as text for screen readers and tests. --}}
        @if ($feedbackMessage)
            <p class="sr-only">{{ $feedbackMessage }}</p>
        @endif

        {{-- Shown to the shopper as a toast (see the storefront layout); kept here as text for screen readers and tests. --}}
        @if ($errorMessage)
            <p class="sr-only">{{ $errorMessage }}</p>
        @endif

        @if ($this->isSellerOnVacation)
            <div class="flex items-start gap-3 p-4 rounded-lg bg-amber-50 ring-1 ring-amber-300 text-amber-950" role="status">
                <svg class="w-5 h-5 shrink-0 mt-0.5 text-amber-700" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M12 9v4m0 4h.01M10.3 3.9L1.8 18a2 2 0 001.7 3h17a2 2 0 001.7-3L13.7 3.9a2 2 0 00-3.4 0z"/></svg>
                <div class="space-y-1 text-sm">
                    <p class="font-bold">Currently on Vacation Mode</p>
                    <p class="text-amber-900">{{ $product->seller?->sellerProfile?->vacation_message ?: 'Factory closed for Eid holidays. Orders temporarily paused.' }}</p>
                    @if ($product->seller?->sellerProfile?->vacation_ends_at)
                        <p class="text-[0.8125rem] font-semibold">Expected factory reopening: {{ \Carbon\Carbon::parse($product->seller->sellerProfile->vacation_ends_at)->format('d M Y') }}</p>
                    @endif
                </div>
            </div>
        @endif

    <!-- ================= PRODUCT: gallery on the left, the buying panel on the right ================= -->
    <div class="grid grid-cols-1 lg:grid-cols-12 gap-8 lg:gap-12 items-start">
        <!-- Gallery -->
        <div class="lg:col-span-7 space-y-3 lg:sticky lg:top-36">
            <div
                x-data="{ zoomed: false, originX: '50%', originY: '50%' }"
                @mousemove="
                    const rect = $el.getBoundingClientRect();
                    originX = ((($event.clientX - rect.left) / rect.width) * 100) + '%';
                    originY = ((($event.clientY - rect.top) / rect.height) * 100) + '%';
                "
                @mouseenter="zoomed = window.matchMedia('(pointer: fine)').matches"
                @mouseleave="zoomed = false"
                class="relative aspect-square rounded-lg bg-white ring-1 ring-ink-200 overflow-hidden cursor-zoom-in"
            >
                <img
                    src="{{ $currentMainImage }}"
                    alt="{{ $product->title }}"
                    class="w-full h-full object-contain p-4 sm:p-6 transition-transform duration-200 ease-out"
                    :style="zoomed ? `transform: scale(1.7); transform-origin: ${originX} ${originY};` : ''"
                    fetchpriority="high"
                />

                <div class="absolute top-3 left-3 flex flex-col items-start gap-1.5 pointer-events-none">
                    @if ($product->is_flash_sale_active)
                        <span class="stamp stamp-deal"><x-storefront.icon name="bolt" class="w-3.5 h-3.5" /> Flash Sale −{{ $product->discount_percentage }}%</span>
                    @elseif ($product->discount_percentage)
                        <span class="stamp stamp-deal">−{{ $product->discount_percentage }}% OFF</span>
                    @endif
                </div>

                <button
                    type="button"
                    wire:click="toggleFullscreenGallery"
                    class="absolute bottom-3 right-3 grid place-items-center w-10 h-10 rounded-md bg-white/95 ring-1 ring-ink-200 text-ink-800 hover:text-ink-950 hover:ring-ink-400 transition cursor-pointer"
                    aria-label="View photos full screen"
                >
                    <svg class="w-5 h-5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M4 8V4h4M20 8V4h-4M4 16v4h4M20 16v4h-4"/></svg>
                </button>
            </div>

            @if (count($galleryImages) > 1)
                <div class="flex items-center gap-2 overflow-x-auto no-scrollbar p-1 -m-1">
                    @foreach ($galleryImages as $idx => $img)
                        <button
                            type="button"
                            wire:click="selectImage({{ $idx }})"
                            class="shrink-0 w-16 h-16 sm:w-20 sm:h-20 rounded-md bg-white p-1 overflow-hidden transition cursor-pointer {{ $activeImageIndex === $idx ? 'ring-2 ring-ink-950' : 'ring-1 ring-ink-200 opacity-75 hover:opacity-100 hover:ring-ink-400' }}"
                            aria-label="Show photo {{ $idx + 1 }}"
                            aria-pressed="{{ $activeImageIndex === $idx ? 'true' : 'false' }}"
                        >
                            <img src="{{ $img }}" alt="" class="w-full h-full object-contain"/>
                        </button>
                    @endforeach
                </div>
            @endif
        </div>

        <!-- Buying panel -->
        <div class="lg:col-span-5 space-y-6">
            <div class="space-y-3">
                <div class="flex flex-wrap items-center gap-x-3 gap-y-1 lot-line">
                    @if ($product->brand)
                        <span class="!text-brand-700 font-bold">{{ $product->brand->name }}</span>
                    @endif
                    @if ($product->model_number)
                        <span>Model {{ $product->model_number }}</span>
                    @endif
                    @if ($product->sku)
                        <span>SKU {{ $product->sku }}</span>
                    @endif
                </div>

                <h1 class="text-[1.625rem] sm:text-[2rem] font-extrabold leading-[1.12] text-ink-950 text-balance" style="font-stretch: 108%">
                    {{ $product->title }}
                </h1>

                <div class="flex flex-wrap items-center gap-x-3 gap-y-1.5 text-[0.8125rem]">
                    <span class="inline-flex items-center gap-1.5">
                        <x-storefront.stars :rating="$averageRating" class="w-4 h-4" />
                        <span class="font-bold text-ink-900">{{ $averageRating > 0 ? number_format($averageRating, 1) : 'New' }}</span>
                    </span>
                    <button type="button" @click="$wire.set('activeTab', 'reviews'); $nextTick(() => document.getElementById('product-info')?.scrollIntoView({ behavior: 'smooth' }))" class="font-semibold text-ink-700 underline underline-offset-4 decoration-ink-300 hover:text-ink-950 hover:decoration-ink-900 cursor-pointer">
                        {{ $totalReviews }} {{ Str::plural('rating', $totalReviews) }}
                    </button>
                    @if ($product->variations->isNotEmpty())
                        @if ($stockOnHand > 0)
                            <span class="inline-flex items-center gap-1.5 font-semibold text-brand-700">
                                <span class="w-2 h-2 rounded-full bg-emerald-600" aria-hidden="true"></span>
                                {{ $stockOnHand <= 5 ? 'Only '.$stockOnHand.' left in stock' : 'In stock' }}
                            </span>
                        @else
                            <span class="stamp stamp-struck">Out of stock</span>
                        @endif
                    @endif
                </div>
            </div>

            @if ($product->is_flash_sale_active && ($offer = $product->liveFlashOffer()))
                <div class="relative overflow-hidden p-4 rounded-lg bg-deal-800 text-white space-y-3">
                    <div class="guilloche absolute -right-24 -top-24 w-64 h-64 text-deal-700 pointer-events-none" aria-hidden="true"></div>
                    <div class="relative flex flex-wrap items-center justify-between gap-3">
                        <a href="{{ route('flash-sales.show', $offer->flashSale->slug) }}" class="inline-flex items-center gap-2 text-sm font-bold underline underline-offset-4 decoration-white/40 hover:decoration-white">
                            <x-storefront.icon name="bolt" class="w-4 h-4" />
                            {{ $offer->flashSale->name }}
                        </a>
                        <x-storefront.flash-countdown :ends-at="$offer->flashSale->ends_at" label="Ends in:" />
                    </div>
                    @if ($offer->per_customer_limit || $offer->stock_limit !== null)
                        @php
                            $unitsLeft = $offer->stock_limit !== null ? max(0, $offer->stock_limit - $offer->unitsSold()) : null;
                        @endphp
                        <div class="relative flex flex-wrap items-center gap-x-4 gap-y-1 text-[0.8125rem] text-deal-100">
                            @if ($unitsLeft !== null)
                                <span class="font-bold text-white tabular-nums">{{ $unitsLeft > 0 ? $unitsLeft.' of '.$offer->stock_limit.' left at this price' : 'Deal stock sold out' }}</span>
                            @endif
                            @if ($offer->per_customer_limit)
                                <span>Limit {{ $offer->per_customer_limit }} per customer</span>
                            @endif
                        </div>
                        @if ($unitsLeft !== null && $offer->stock_limit > 0)
                            <div class="relative h-1.5 rounded-full bg-white/20 overflow-hidden" aria-hidden="true">
                                <div class="h-full rounded-full bg-white" style="width: {{ ((int) round(100 * ($offer->stock_limit - $unitsLeft) / $offer->stock_limit)) }}%"></div>
                            </div>
                        @endif
                    @endif
                </div>
            @endif

            <!-- Price -->
            <div class="py-5 border-y border-ink-200 space-y-3">
                <div class="flex flex-wrap items-baseline gap-x-3 gap-y-2">
                    <span class="denomination text-[2.5rem] sm:text-[2.875rem] leading-none {{ $product->is_flash_sale_active ? 'text-deal-700' : 'text-ink-950' }}">
                        <span class="text-[0.62em] align-[0.18em] mr-0.5">৳</span>{{ number_format($product->effective_selling_price, 0) }}
                    </span>
                    @if ($isDiscounted)
                        <span class="text-base text-ink-500 line-through tabular-nums">৳{{ number_format((float) $product->regular_price, 0) }}</span>
                        <span class="stamp stamp-deal">−{{ $product->discount_percentage }}%</span>
                    @endif
                </div>
                @if ($isDiscounted)
                    <p class="text-sm font-bold text-ink-900 tabular-nums">Save ৳{{ number_format($product->savings_amount, 0) }}</p>
                @endif

                <ul class="grid gap-1.5 pt-1 text-[0.8125rem] text-ink-700">
                    <li class="flex items-center gap-2">
                        <x-storefront.icon name="truck" class="w-4 h-4 shrink-0 text-ink-500" />
                        <span>{{ $product->delivery_info ?: 'Delivery inside Dhaka in '.app(\App\Services\Settings\StoreConfigurationService::class)->getDeliverySla('inside_dhaka') }}</span>
                    </li>
                    @if ($product->displayableWarranty())
                        <li class="flex items-center gap-2">
                            <x-storefront.icon name="shield" class="w-4 h-4 shrink-0 text-ink-500" />
                            <span>{{ $product->displayableWarranty() }}</span>
                        </li>
                    @endif
                </ul>
            </div>

            <!-- Options -->
            @if ($product->variations->isNotEmpty())
                <fieldset class="space-y-2.5">
                    <legend class="text-sm font-bold text-ink-950">
                        Choose an option
                        @if ($selectedVariation)
                            <span class="font-normal text-ink-600">: {{ $selectedVariation->attributeValues->map(fn ($av) => $av->value)->implode(' / ') ?: $selectedVariation->sku }}</span>
                        @endif
                    </legend>
                    <div class="flex flex-wrap gap-2">
                        @foreach ($product->variations as $var)
                            @php
                                $varAttrLabel = $var->attributeValues->map(fn ($av) => $av->value)->implode(' - ');
                                $isChosen = $selectedVariationId === $var->id;
                            @endphp
                            <button
                                type="button"
                                wire:click="$set('selectedVariationId', {{ $var->id }})"
                                class="min-h-11 px-3.5 py-2 rounded-md text-left transition cursor-pointer {{ $isChosen ? 'ring-2 ring-ink-950 bg-white' : 'ring-1 ring-ink-300 bg-white hover:ring-ink-700' }} {{ (int) $var->stock_quantity <= 0 ? 'opacity-60' : '' }}"
                                aria-pressed="{{ $isChosen ? 'true' : 'false' }}"
                            >
                                <span class="block text-[0.8125rem] font-bold text-ink-950">{{ $varAttrLabel ?: $var->sku }}</span>
                                <span class="block lot-line">{{ (int) $var->stock_quantity > 0 ? 'Stock: '.$var->stock_quantity.' units' : 'Out of stock' }}</span>
                            </button>
                        @endforeach
                    </div>
                </fieldset>
            @endif

            <!-- Quantity and purchase -->
            @if ($this->isSellerOnVacation)
                <div class="p-3 rounded-md bg-amber-50 ring-1 ring-amber-300 text-amber-950 text-sm font-bold text-center">
                    Store on Vacation (Ordering Disabled)
                </div>
            @else
                <div class="space-y-3">
                    <div class="flex items-center gap-3">
                        <span id="pdp-qty-label" class="text-sm font-bold text-ink-950">Quantity</span>
                        <div class="stepper" role="group" aria-labelledby="pdp-qty-label">
                            <button type="button" wire:click="$set('retailQuantity', {{ max(1, $retailQuantity - 1) }})" aria-label="Decrease quantity" @disabled($retailQuantity <= 1)>
                                <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" d="M5 12h14"/></svg>
                            </button>
                            <input type="number" min="1" inputmode="numeric" wire:model.live.debounce.400ms="retailQuantity" aria-label="Quantity" />
                            <button type="button" wire:click="$set('retailQuantity', {{ $retailQuantity + 1 }})" aria-label="Increase quantity">
                                <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" d="M12 5v14M5 12h14"/></svg>
                            </button>
                        </div>
                    </div>

                    <div id="pdp-buy-row" class="flex items-stretch gap-2.5">
                        <button type="button" wire:click="addToCartRetail" wire:loading.attr="disabled" wire:target="addToCartRetail" class="btn btn-lg btn-outline flex-1">
                            <span wire:loading.remove wire:target="addToCartRetail">Add to Cart</span>
                            <span wire:loading wire:target="addToCartRetail" class="inline-flex items-center gap-2">
                                <span class="w-4 h-4 rounded-full border-2 border-ink-300 border-t-ink-900 animate-spin" aria-hidden="true"></span>
                                Adding
                            </span>
                        </button>
                        <button type="button" wire:click="buyNowRetail" wire:loading.attr="disabled" wire:target="buyNowRetail" class="btn btn-lg {{ $product->is_flash_sale_active ? 'btn-deal' : 'btn-primary' }} flex-1">
                            Buy Now
                        </button>
                        <button
                            type="button"
                            wire:click="toggleWishlist"
                            x-data
                            @click="$el.animate([{ transform: 'scale(1)' }, { transform: 'scale(1.15)' }, { transform: 'scale(1)' }], { duration: 360, easing: 'cubic-bezier(0.22, 1, 0.36, 1)' })"
                            class="grid place-items-center w-12 shrink-0 rounded-lg bg-white ring-1 transition cursor-pointer {{ $isInWishlist ? 'ring-deal-600 text-deal-600' : 'ring-ink-300 text-ink-700 hover:ring-ink-700 hover:text-ink-950' }}"
                            aria-label="{{ $isInWishlist ? 'Remove from Wishlist' : 'Add to Wishlist' }}"
                            aria-pressed="{{ $isInWishlist ? 'true' : 'false' }}"
                        >
                            <svg class="w-5 h-5 {{ $isInWishlist ? 'fill-deal-600' : 'fill-none' }}" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M12 20.25s-7.5-4.6-7.5-10.1A4.15 4.15 0 0112 7.6a4.15 4.15 0 017.5 2.55c0 5.5-7.5 10.1-7.5 10.1z"/></svg>
                        </button>
                    </div>

                    <p class="flex items-center gap-2 text-[0.8125rem] text-ink-600">
                        <svg class="w-4 h-4 shrink-0 text-brand-700" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M12 3l7 3v5c0 4.5-3 8.3-7 10-4-1.7-7-5.5-7-10V6l7-3z"/></svg>
                        Your payment is held until your order is delivered.
                    </p>
                </div>
            @endif

            <!-- Seller -->
            <div class="flex items-center gap-3 py-4 border-y border-ink-200">
                <span class="relative grid place-items-center w-11 h-11 shrink-0 rounded-full bg-brand-800 text-white overflow-hidden" aria-hidden="true">
                    <span class="guilloche absolute inset-[-40%] text-brand-600"></span>
                    <span class="relative font-extrabold uppercase" style="font-stretch: 125%">{{ mb_substr($product->seller?->sellerProfile?->store_name ?? $product->seller?->name ?? 'B', 0, 1) }}</span>
                </span>
                <div class="min-w-0 flex-1">
                    <p class="text-xs text-ink-600">Sold &amp; Fulfilled by</p>
                    <div class="flex flex-wrap items-center gap-x-2 gap-y-1">
                        @if ($product->seller?->sellerProfile?->store_slug)
                            <a href="{{ route('store.show', $product->seller->sellerProfile->store_slug) }}" class="text-[0.9375rem] font-bold text-ink-950 hover:underline truncate">{{ $product->seller->sellerProfile->store_name }}</a>
                        @else
                            <span class="text-[0.9375rem] font-bold text-ink-950">{{ $product->seller?->name ?? 'Verified Merchant' }}</span>
                        @endif
                        <span class="seal">
                            <svg class="w-3 h-3" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path fill-rule="evenodd" d="M16.7 5.3a1 1 0 010 1.4l-8 8a1 1 0 01-1.4 0l-4-4a1 1 0 011.4-1.4L8 12.58l7.3-7.3a1 1 0 011.4 0z" clip-rule="evenodd"/></svg>
                            Verified business
                        </span>
                    </div>
                    @if ($product->unit)
                        <p class="mt-0.5 lot-line">Sold per {{ $product->unit->name }} ({{ $product->unit->symbol }})</p>
                    @endif
                </div>
            </div>

            @if ($mixMatchOffer)
                @php
                    $mixMatchPricingService = app(\App\Services\Promotions\MixMatchPricing::class);
                    $mixMatchBasePrice = (float) ($retailPrice?->unit_price ?? $wholesalePrice?->unit_price ?? $this->product->regular_price ?? 0);
                @endphp
                <!-- Mix & Match offer: tiers over the store's eligible products together -->
                <section class="p-4 rounded-lg bg-white ring-1 ring-ink-200 space-y-3" aria-label="Mix & Match offer">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <div class="flex flex-wrap items-center gap-2">
                            <span class="stamp stamp-brand">Mix &amp; Match</span>
                            <span class="text-sm font-bold text-ink-950">{{ $mixMatchOffer->name }}</span>
                        </div>
                        @if ($mixMatchCartGroup)
                            <span class="text-[0.8125rem] font-semibold text-brand-800 tabular-nums">{{ $mixMatchCartGroup['quantity'] }} in cart</span>
                        @endif
                    </div>

                    @if ($mixMatchCartGroup)
                        @php
                            $mmProgress = $mixMatchCartGroup['next_min_quantity']
                                ? min(100, (int) round(100 * $mixMatchCartGroup['quantity'] / $mixMatchCartGroup['next_min_quantity']))
                                : 100;
                        @endphp
                        <div class="space-y-1.5">
                            <div class="w-full bg-ink-100 rounded-full h-1.5 overflow-hidden">
                                <div class="h-1.5 rounded-full transition-all duration-500 {{ $mixMatchCartGroup['next_min_quantity'] ? 'bg-brand-700' : 'bg-emerald-600' }}" style="width: {{ $mmProgress }}%"></div>
                            </div>
                            <p class="text-[0.8125rem] font-semibold {{ $mixMatchCartGroup['next_min_quantity'] ? 'text-ink-900' : 'text-brand-700' }} tabular-nums">
                                @if ($mixMatchCartGroup['next_min_quantity'])
                                    You have {{ $mixMatchCartGroup['quantity'] }} pcs in cart — add {{ $mixMatchCartGroup['units_to_next'] }} more to get {{ \App\Services\Promotions\MixMatchPricing::formatPercent($mixMatchCartGroup['next_percent']) }}% off
                                @else
                                    Top discount unlocked in cart: {{ \App\Services\Promotions\MixMatchPricing::formatPercent($mixMatchCartGroup['percent']) }}% off
                                @endif
                            </p>
                        </div>
                    @endif

                    <table class="w-full text-left text-[0.8125rem] border-t border-ink-200">
                        <thead class="text-ink-600">
                            <tr class="border-b border-ink-200">
                                <th scope="col" class="py-2 font-semibold">Quantity</th>
                                <th scope="col" class="py-2 font-semibold text-right">Discount</th>
                                @if ($mixMatchBasePrice > 0)
                                    <th scope="col" class="py-2 font-semibold text-right">Your price</th>
                                @endif
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-ink-100">
                            @foreach ($mixMatchOffer->tiers as $offerTier)
                                <tr>
                                    <td class="py-2 font-semibold text-ink-900 tabular-nums">{{ $offerTier->min_quantity }}+</td>
                                    <td class="py-2 text-right font-bold text-brand-800 tabular-nums">{{ \App\Services\Promotions\MixMatchPricing::formatPercent($offerTier->discount_percent) }}% OFF</td>
                                    @if ($mixMatchBasePrice > 0)
                                        <td class="py-2 text-right font-bold text-ink-950 tabular-nums">৳{{ number_format($mixMatchPricingService->discountedPrice($mixMatchBasePrice, (float) $offerTier->discount_percent), 2) }}</td>
                                    @endif
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                    <div class="flex flex-wrap items-center justify-between gap-x-3 gap-y-1 text-[0.8125rem]">
                        <p class="text-ink-600">Mix any eligible products from this store to reach a tier.</p>
                        <a href="{{ route('mix-match.show', $mixMatchOffer) }}" class="text-link">See eligible products</a>
                    </div>
                </section>
            @endif

            @if ($canSeeWholesalePrices)
                <!-- Wholesale: the tier ladder lights up the price your quantity has reached -->
                @php
                    $ladderTiers = $wholesaleTiers->values();
                    $matrixEnabled = $isWholesaleUser && $product->variations->isNotEmpty();
                @endphp
                <section
                    class="relative overflow-hidden rounded-lg bg-brand-900 text-white"
                    aria-labelledby="wholesale-ladder-heading"
                    x-data="{
                        minimum: {{ $mixMatchOffer ? 1 : (int) ($wholesaleMinimum ?? 1) }},
                        get chosen() { return Object.values($wire.matrixQuantities ?? {}).reduce((sum, quantity) => sum + Math.max(0, parseInt(quantity) || 0), 0) },
                        reached(min, max) { return this.chosen >= min && (max === null || this.chosen <= max) },
                    }"
                >
                    <div class="guilloche absolute -right-28 -top-32 w-80 h-80 text-brand-700/70 pointer-events-none" aria-hidden="true"></div>

                    <div class="relative p-4 sm:p-5 space-y-4">
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <h2 id="wholesale-ladder-heading" class="flex items-center gap-2 text-base font-extrabold" style="font-stretch: 112%">
                                Factory Volume Tier Brackets
                                <span class="stamp bg-foil text-ink-950">B2B</span>
                            </h2>
                            <button type="button" wire:click="openRfqModal" class="text-[0.8125rem] font-bold text-white underline underline-offset-4 decoration-white/40 hover:decoration-white cursor-pointer">
                                Request a custom quote
                            </button>
                        </div>

                        @if ($ladderTiers->isNotEmpty())
                            <ol class="rounded-md ring-1 ring-brand-600 overflow-hidden divide-y divide-brand-700" aria-label="Wholesale prices by quantity">
                                @foreach ($ladderTiers as $tier)
                                    @php
                                        $rangeLabel = $tier->max_quantity
                                            ? "{$tier->min_quantity} – {$tier->max_quantity} ".$unitFor($tier->max_quantity)
                                            : "{$tier->min_quantity}+ ".$unitFor($tier->min_quantity);
                                    @endphp
                                    <li
                                        class="flex items-center justify-between gap-3 px-3.5 py-3 transition-colors duration-300 {{ $matrixEnabled ? '' : 'bg-brand-900/60' }}"
                                        @if ($matrixEnabled)
                                            :class="reached({{ (int) $tier->min_quantity }}, {{ $tier->max_quantity ? (int) $tier->max_quantity : 'null' }}) ? 'bg-foil text-ink-950' : 'bg-brand-900/60'"
                                        @endif
                                    >
                                        <span class="flex items-center gap-2.5 min-w-0">
                                            <span class="text-sm font-semibold tabular-nums">{{ $rangeLabel }}</span>
                                            @if ($matrixEnabled)
                                                <span x-show="reached({{ (int) $tier->min_quantity }}, {{ $tier->max_quantity ? (int) $tier->max_quantity : 'null' }})" x-cloak class="stamp bg-ink-950 text-white">Your price</span>
                                            @endif
                                        </span>
                                        <span class="text-right shrink-0">
                                            <span class="denomination text-lg leading-none">৳{{ number_format((float) $tier->unit_price, 2) }}</span>
                                            <span class="block text-[11px] opacity-75">per {{ $unitSymbol ?: 'piece' }}</span>
                                        </span>
                                    </li>
                                @endforeach
                            </ol>
                        @endif

                        @if ($wholesaleMinimum)
                            <p class="flex items-start gap-2 text-[0.8125rem] text-brand-100">
                                <svg class="w-4 h-4 mt-px shrink-0 text-foil" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
                                @if ($mixMatchOffer)
                                    <span><strong class="text-white">Min. {{ $wholesaleMinimum }} — or mix with eligible products</strong></span>
                                @else
                                    <span><strong class="text-white">Minimum order: {{ $wholesaleMinimum }} {{ $unitFor($wholesaleMinimum) }}</strong>, all options together. Mix colours and sizes as you like.</span>
                                @endif
                            </p>
                        @endif
                    </div>

                    @if ($matrixEnabled)
                        <div class="relative bg-white text-ink-900 p-4 sm:p-5 space-y-3">
                            <h3 class="text-sm font-bold text-ink-950">Order in bulk by option</h3>
                            <div class="rounded-md ring-1 ring-ink-200 overflow-hidden">
                                <table class="w-full text-left text-[0.8125rem]">
                                    <thead class="bg-ink-50 text-ink-600">
                                        <tr class="border-b border-ink-200">
                                            <th scope="col" class="px-3 py-2 font-semibold">Option</th>
                                            <th scope="col" class="px-3 py-2 font-semibold">Stock</th>
                                            <th scope="col" class="px-3 py-2 font-semibold text-right w-28">Order qty</th>
                                        </tr>
                                    </thead>
                                    <tbody class="divide-y divide-ink-100">
                                        @foreach ($product->variations as $var)
                                            <tr>
                                                <td class="px-3 py-2">
                                                    <span class="block font-semibold text-ink-900">{{ $var->sku }}</span>
                                                    <span class="block text-xs text-ink-600">{{ $var->attributeValues->pluck('value')->implode(', ') }}</span>
                                                </td>
                                                <td class="px-3 py-2 text-ink-700 tabular-nums">{{ $var->stock_quantity }} units</td>
                                                <td class="px-3 py-2 text-right">
                                                    <label for="matrix-qty-{{ $var->id }}" class="sr-only">Order quantity for {{ $var->sku }}</label>
                                                    <input id="matrix-qty-{{ $var->id }}" type="number" min="0" inputmode="numeric" wire:model="matrixQuantities.{{ $var->id }}" class="w-20 h-10 px-2 text-right rounded-md border font-bold tabular-nums"/>
                                                </td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                            @if ($this->isSellerOnVacation)
                                <button disabled class="btn w-full bg-ink-100 text-ink-600 cursor-not-allowed">Factory dispatches paused in Vacation Mode</button>
                            @else
                                <div class="flex items-center justify-between gap-3 text-[0.8125rem]" aria-live="polite">
                                    <span class="text-ink-600">Chosen so far</span>
                                    <span class="font-bold tabular-nums" :class="chosen >= minimum ? 'text-brand-700' : 'text-ink-900'">
                                        @if ($mixMatchOffer)
                                            <span x-text="chosen">0</span> {{ $unitFor(2) }} chosen · min. {{ (int) ($wholesaleMinimum ?? 1) }} with eligible products
                                        @else
                                            <span x-text="chosen">0</span> chosen · minimum {{ (int) ($wholesaleMinimum ?? 1) }} {{ $unitFor($wholesaleMinimum ?? 1) }}
                                        @endif
                                    </span>
                                </div>
                                <button type="button" wire:click="addBulkMatrixToCart" wire:loading.attr="disabled" wire:target="addBulkMatrixToCart" class="btn btn-lg btn-primary w-full">
                                    Add Bulk Wholesale Lot to Cart
                                </button>
                            @endif
                        </div>
                    @endif
                </section>
            @elseif ($wholesaleTiers->isNotEmpty())
                <div class="p-4 rounded-lg bg-white ring-1 ring-ink-200 text-sm text-ink-700 space-y-1">
                    @if ($isWholesalePending)
                        <p class="font-bold text-ink-950">Your wholesale application is under review</p>
                        <p>You will see bulk prices for this product once your business account is approved.</p>
                    @else
                        <p class="font-bold text-ink-950">Lower prices for bulk orders</p>
                        <p>Business buyers get lower prices when they buy in bulk.@if ($wholesaleMinimum) Bulk orders start at {{ $wholesaleMinimum }} {{ $unitFor($wholesaleMinimum) }}.@endif</p>
                        <a href="{{ route('wholesale.upgrade') }}" class="text-link inline-block pt-1">Apply for wholesale prices</a>
                    @endif
                </div>
            @endif
        </div>
    </div>
    </div>

    <!-- ================= GOES WELL WITH ================= -->
    @if ($frequentlyBoughtTogether->isNotEmpty())
        @php
            $bundleItem = $frequentlyBoughtTogether->first();
            $bundlePrice = $product->effective_selling_price + $bundleItem->effective_selling_price;
        @endphp
        <section aria-labelledby="bundle-heading" class="border-y border-ink-200 py-6 sm:py-8">
            <div class="flex flex-col lg:flex-row lg:items-center justify-between gap-6">
                <div class="space-y-4 min-w-0">
                    <div>
                        <h2 id="bundle-heading" class="section-title !text-xl">Goes Well With</h2>
                        <p class="mt-1 text-sm text-ink-600">Another product from the same category you can add in one click.</p>
                    </div>
                    <div class="flex flex-wrap items-center gap-3 sm:gap-4">
                        @foreach ([$product, $bundleItem] as $bundleProduct)
                            @if (! $loop->first)
                                <span class="text-2xl font-light text-ink-400" aria-hidden="true">+</span>
                            @endif
                            <div class="flex items-center gap-3 min-w-0">
                                <span class="w-16 h-16 shrink-0 rounded-md bg-white ring-1 ring-ink-200 p-1">
                                    <img src="{{ $bundleProduct->primaryImage?->public_url ?? ($loop->first ? $currentMainImage : 'https://images.unsplash.com/photo-1505740420928-5e560c06d30e?w=200') }}" alt="{{ $bundleProduct->title }}" class="w-full h-full object-contain"/>
                                </span>
                                <span class="max-w-[12rem] min-w-0">
                                    <span class="block text-[0.8125rem] font-semibold text-ink-900 line-clamp-2">{{ $bundleProduct->title }}</span>
                                    <span class="block denomination text-sm text-ink-950">৳{{ number_format($bundleProduct->effective_selling_price, 0) }}</span>
                                </span>
                            </div>
                        @endforeach
                    </div>
                </div>

                <div class="flex items-center justify-between lg:justify-end gap-5 shrink-0 p-4 rounded-lg bg-white ring-1 ring-ink-200">
                    <div>
                        <p class="text-xs font-semibold text-ink-600">Total Bundle Price:</p>
                        <p class="denomination text-2xl text-ink-950">৳{{ number_format($bundlePrice, 0) }}</p>
                    </div>
                    <button type="button" wire:click="addBundleToCart({{ $bundleItem->id }})" wire:loading.attr="disabled" wire:target="addBundleToCart" class="btn btn-primary">
                        Add Both to Cart
                    </button>
                </div>
            </div>
        </section>
    @endif

    <!-- ================= PRODUCT INFORMATION ================= -->
    @php
        $infoTabs = [
            'specifications' => 'Technical Specifications',
            'features' => 'Key Features',
            'description' => 'Full Description',
            'warranty' => 'Warranty & Service',
            'delivery' => 'Delivery & Returns',
            'reviews' => 'Buyer Reviews ('.$totalReviews.')',
        ];
        $tabStoreConfig = app(\App\Services\Settings\StoreConfigurationService::class);
    @endphp
    <section id="product-info" class="scroll-mt-36" aria-label="Product information">
        <div class="cell-strip border-y border-ink-200 bg-white -mx-4 sm:mx-0" role="tablist" aria-label="Product information">
            @foreach ($infoTabs as $tabKey => $tabLabel)
                <button
                    type="button"
                    role="tab"
                    id="tab-{{ $tabKey }}"
                    aria-controls="panel-{{ $tabKey }}"
                    aria-selected="{{ $activeTab === $tabKey ? 'true' : 'false' }}"
                    wire:click="$set('activeTab', '{{ $tabKey }}')"
                    class="cell cursor-pointer {{ $activeTab === $tabKey ? 'is-active' : '' }}"
                >
                    {{ $tabLabel }}
                </button>
            @endforeach
        </div>

        <div class="pt-8 sm:pt-10">
            <!-- Specifications -->
            <div id="panel-specifications" role="tabpanel" aria-labelledby="tab-specifications" x-show="$wire.activeTab === 'specifications'" class="max-w-4xl space-y-6">
                <div>
                    <h3 class="text-xl font-extrabold text-ink-950" style="font-stretch: 110%">Technical Specifications</h3>
                    <p class="mt-1 text-sm text-ink-600">Verified factory technical specifications for model {{ $product->model_number ?? $product->sku }}</p>
                </div>

                @if (!empty($product->specifications) && is_array($product->specifications))
                    <div class="space-y-6">
                        @foreach ($product->specifications as $groupTitle => $groupItems)
                            <div>
                                <h4 class="pb-2 text-sm font-bold text-ink-950 border-b-2 border-ink-950">{{ $groupTitle }}</h4>
                                <dl class="divide-y divide-ink-200 text-sm">
                                    @if (is_array($groupItems))
                                        @foreach ($groupItems as $key => $val)
                                            <div class="grid grid-cols-1 sm:grid-cols-3 gap-x-4 gap-y-0.5 py-2.5">
                                                <dt class="text-ink-600">{{ $key }}</dt>
                                                <dd class="sm:col-span-2 font-medium text-ink-950">{{ is_array($val) ? implode(', ', $val) : $val }}</dd>
                                            </div>
                                        @endforeach
                                    @else
                                        <div class="py-2.5 text-ink-800">{{ $groupItems }}</div>
                                    @endif
                                </dl>
                            </div>
                        @endforeach
                    </div>
                @else
                    <p class="text-sm text-ink-700 leading-relaxed">Standard retail specifications apply. Please refer to description and product packaging for detailed user parameters.</p>
                @endif
            </div>

            <!-- Features -->
            <div id="panel-features" role="tabpanel" aria-labelledby="tab-features" x-show="$wire.activeTab === 'features'" x-cloak class="max-w-3xl space-y-5">
                <h3 class="text-xl font-extrabold text-ink-950" style="font-stretch: 110%">Key Features &amp; Highlights</h3>
                @if (!empty($product->features) && is_array($product->features))
                    <ul class="divide-y divide-ink-200 border-y border-ink-200 text-sm text-ink-800">
                        @foreach ($product->features as $feature)
                            <li class="flex items-start gap-3 py-3">
                                <x-storefront.icon name="check" class="w-4 h-4 mt-0.5 shrink-0 text-brand-700" />
                                <span class="leading-relaxed">{{ $feature }}</span>
                            </li>
                        @endforeach
                    </ul>
                @else
                    <p class="text-sm text-ink-700">{{ $product->short_description }}</p>
                @endif
            </div>

            <!-- Description -->
            <div id="panel-description" role="tabpanel" aria-labelledby="tab-description" x-show="$wire.activeTab === 'description'" x-cloak class="max-w-[68ch] space-y-4">
                <h3 class="text-xl font-extrabold text-ink-950" style="font-stretch: 110%">Product Overview</h3>
                <p class="text-[0.9375rem] leading-relaxed text-ink-800 whitespace-pre-line">{{ $product->full_description ?? $product->short_description }}</p>
            </div>

            <!-- Warranty (only what the seller entered) -->
            <div id="panel-warranty" role="tabpanel" aria-labelledby="tab-warranty" x-show="$wire.activeTab === 'warranty'" x-cloak class="max-w-3xl space-y-4">
                <div>
                    <h3 class="text-xl font-extrabold text-ink-950" style="font-stretch: 110%">Warranty</h3>
                    <p class="mt-1 text-sm text-ink-600">As provided by {{ $product->seller?->sellerProfile?->store_name ?? 'the seller' }}</p>
                </div>
                <div class="p-5 rounded-lg bg-white ring-1 ring-ink-200 space-y-3 text-sm">
                    @if ($product->displayableWarranty() || $product->warranty_policy)
                        @if ($product->displayableWarranty())
                            <p class="flex items-center gap-2 font-bold text-ink-950"><x-storefront.icon name="shield" class="w-4 h-4 text-brand-700" /> {{ $product->displayableWarranty() }}</p>
                        @endif
                        @if ($product->warranty_policy)
                            <p class="text-ink-700 leading-relaxed">{{ $product->warranty_policy }}</p>
                        @endif
                        <p class="pt-3 border-t border-ink-200 text-[0.8125rem] text-ink-600">Keep your invoice: you will need it for any warranty claim.</p>
                    @else
                        <p class="text-ink-700">The seller has not listed a warranty for this product. Ask the seller before you buy if a warranty matters to you.</p>
                    @endif
                </div>
            </div>

            <!-- Delivery & returns (from admin delivery settings and the return policy) -->
            <div id="panel-delivery" role="tabpanel" aria-labelledby="tab-delivery" x-show="$wire.activeTab === 'delivery'" x-cloak class="max-w-3xl space-y-4">
                <div>
                    <h3 class="text-xl font-extrabold text-ink-950" style="font-stretch: 110%">Delivery &amp; Returns</h3>
                    <p class="mt-1 text-sm text-ink-600">Delivery times by area and how returns work</p>
                </div>
                <dl class="divide-y divide-ink-200 border-y border-ink-200 text-sm">
                    @foreach (\App\Services\Logistics\ShippingCalculatorService::ZONE_LABELS as $zone => $zoneLabel)
                        <div class="grid sm:grid-cols-3 gap-x-4 gap-y-0.5 py-3">
                            <dt class="font-bold text-ink-950">{{ $zoneLabel }}</dt>
                            <dd class="sm:col-span-2 text-ink-700">Usually delivered in {{ $tabStoreConfig->getDeliverySla($zone) }}. The delivery fee is shown in your cart and at checkout.</dd>
                        </div>
                    @endforeach
                    <div class="grid sm:grid-cols-3 gap-x-4 gap-y-0.5 py-3">
                        <dt class="font-bold text-ink-950">Returns</dt>
                        <dd class="sm:col-span-2 text-ink-700">Report a damaged, wrong or faulty item within {{ $tabStoreConfig->getEscrowHoldingPeriodHours() }} hours of delivery from "My Orders". <a href="{{ route('pages.returns') }}" class="text-link">Read the return policy</a>.</dd>
                    </div>
                </dl>
            </div>

            <!-- Reviews -->
            <div id="panel-reviews" role="tabpanel" aria-labelledby="tab-reviews" x-show="$wire.activeTab === 'reviews'" x-cloak class="space-y-8">
                <div class="grid grid-cols-1 lg:grid-cols-12 gap-8 items-start">
                    <div class="lg:col-span-5 space-y-5">
                        <div class="flex items-end gap-4">
                            <span class="denomination text-6xl leading-none text-ink-950">{{ $averageRating > 0 ? number_format($averageRating, 1) : '0.0' }}</span>
                            <div class="pb-1">
                                <x-storefront.stars :rating="$averageRating" class="w-5 h-5" />
                                <p class="mt-1 text-[0.8125rem] text-ink-600">out of 5.0 · {{ $totalReviews }} verified ratings</p>
                            </div>
                        </div>

                        <div class="space-y-1 pt-4 border-t border-ink-200 text-[0.8125rem]">
                            @foreach ([5, 4, 3, 2, 1] as $star)
                                <button type="button" wire:click="setFilterRating('{{ $star }}')" class="w-full flex items-center gap-3 min-h-9 rounded-md px-1 hover:bg-white cursor-pointer {{ $reviewFilterRating === (string) $star ? 'bg-white ring-1 ring-ink-300' : '' }}" aria-pressed="{{ $reviewFilterRating === (string) $star ? 'true' : 'false' }}">
                                    <span class="w-14 text-left font-semibold text-ink-800 tabular-nums">{{ $star }} {{ str('star')->plural($star) }}</span>
                                    <span class="flex-1 h-2 rounded-full bg-ink-200 overflow-hidden" aria-hidden="true">
                                        <span class="block h-full bg-ink-950 rounded-full" style="width: {{ $ratingDistribution[$star]['percentage'] }}%"></span>
                                    </span>
                                    <span class="w-8 text-right text-ink-600 tabular-nums">{{ $ratingDistribution[$star]['count'] }}</span>
                                </button>
                            @endforeach
                        </div>
                    </div>

                    <div class="lg:col-span-7">
                        @auth
                            <div class="p-5 sm:p-6 rounded-lg bg-white ring-1 ring-ink-200 space-y-4">
                                <h4 class="text-base font-bold text-ink-950">Write a Customer Review</h4>
                                @if ($reviewSuccessMessage)
                                    <p class="p-3 rounded-md bg-emerald-50 ring-1 ring-emerald-200 text-emerald-900 text-sm font-semibold" role="status">{{ $reviewSuccessMessage }}</p>
                                @endif
                                @if ($reviewErrorMessage)
                                    <p class="p-3 rounded-md bg-deal-50 ring-1 ring-deal-200 text-deal-800 text-sm font-semibold" role="alert">{{ $reviewErrorMessage }}</p>
                                @endif

                                <form wire:submit="submitReview" class="space-y-4 text-sm">
                                    <fieldset x-data="{ hovered: 0 }">
                                        <legend class="block font-semibold text-ink-800 mb-1">Your Rating *</legend>
                                        <div class="flex items-center gap-1" @mouseleave="hovered = 0">
                                            @foreach ([1 => 'Poor', 2 => 'Below expectation', 3 => 'Average', 4 => 'Very good', 5 => 'Exceptional'] as $ratingValue => $ratingLabel)
                                                <label class="cursor-pointer rounded-md has-[:focus-visible]:outline-2 has-[:focus-visible]:outline-thread-700" @mouseenter="hovered = {{ $ratingValue }}" title="{{ $ratingLabel }}">
                                                    <input type="radio" wire:model="reviewRating" value="{{ $ratingValue }}" class="sr-only"/>
                                                    <svg class="w-8 h-8 transition" :class="(hovered || Number($wire.reviewRating)) >= {{ $ratingValue }} ? 'text-amber-500' : 'text-ink-200'" viewBox="0 0 20 20" aria-hidden="true"><path fill="currentColor" d="M9.049 2.927c.3-.921 1.603-.921 1.902 0l1.07 3.292a1 1 0 00.95.69h3.462c.969 0 1.371 1.24.588 1.81l-2.8 2.034a1 1 0 00-.364 1.118l1.07 3.292c.3.921-.755 1.688-1.54 1.118l-2.8-2.034a1 1 0 00-1.175 0l-2.8 2.034c-.784.57-1.838-.197-1.539-1.118l1.07-3.292a1 1 0 00-.364-1.118L2.98 8.72c-.783-.57-.38-1.81.588-1.81h3.461a1 1 0 00.951-.69l1.07-3.292z"/></svg>
                                                    <span class="sr-only">{{ $ratingValue }} {{ str('star')->plural($ratingValue) }} – {{ $ratingLabel }}</span>
                                                </label>
                                            @endforeach
                                        </div>
                                    </fieldset>
                                    <div>
                                        <label for="review-title" class="block font-semibold text-ink-800 mb-1">Review Headline *</label>
                                        <input id="review-title" type="text" wire:model="reviewTitle" placeholder="e.g. Unmatched 4K Picture Quality" class="w-full h-11 px-3 rounded-md border"/>
                                    </div>
                                    <div>
                                        <label for="review-comment" class="block font-semibold text-ink-800 mb-1">Detailed Feedback *</label>
                                        <textarea id="review-comment" rows="4" wire:model="reviewComment" placeholder="Share your experience regarding delivery, build quality, and performance..." class="w-full py-2.5 px-3 rounded-md border"></textarea>
                                    </div>
                                    <button type="submit" wire:loading.attr="disabled" wire:target="submitReview" class="btn btn-primary">Submit Review</button>
                                </form>
                            </div>
                        @else
                            <div class="p-8 text-center rounded-lg bg-white ring-1 ring-ink-200 space-y-3">
                                <p class="text-sm text-ink-700">Please sign in to write a verified customer review for this product.</p>
                                <a href="{{ route('login', ['redirect' => url()->current()]) }}" class="btn btn-primary">Sign In to Review</a>
                            </div>
                        @endauth
                    </div>
                </div>

                @if ($reviews->isNotEmpty())
                    <ul class="divide-y divide-ink-200 border-t border-ink-200">
                        @foreach ($reviews as $rev)
                            <li class="py-5 space-y-2">
                                <div class="flex flex-wrap items-center justify-between gap-2">
                                    <div class="flex items-center gap-2">
                                        <span class="text-sm font-bold text-ink-950">{{ $rev->user?->name ?? 'Verified Buyer' }}</span>
                                        @if ($rev->is_verified_purchase)
                                            <span class="seal">Verified Purchase</span>
                                        @endif
                                    </div>
                                    <x-storefront.stars :rating="$rev->rating" />
                                </div>
                                <p class="text-sm font-bold text-ink-900">{{ $rev->title }}</p>
                                <p class="text-sm text-ink-700 leading-relaxed max-w-[68ch]">{{ $rev->comment }}</p>
                                @if ($rev->seller_reply)
                                    <div class="mt-3 rounded-lg bg-ink-50 ring-1 ring-ink-200 p-3 text-sm space-y-1">
                                        <p class="font-bold text-ink-950 text-[0.8125rem]">Factory Response from {{ $product->seller?->sellerProfile?->store_name }}</p>
                                        <p class="text-ink-700">{{ $rev->seller_reply }}</p>
                                    </div>
                                @endif
                            </li>
                        @endforeach
                    </ul>
                @endif
            </div>
        </div>
    </section>

    <!-- ================= RELATED PRODUCTS ================= -->
    @if ($relatedProducts->isNotEmpty())
        <section aria-labelledby="related-heading">
            <div class="section-head">
                <div>
                    <h2 id="related-heading" class="section-title">Related Products</h2>
                    <p class="mt-1 text-sm text-ink-600">More options from {{ $product->category?->name }}</p>
                </div>
                <a href="{{ route('catalog.index', ['category' => $product->category?->id]) }}" class="text-link text-sm shrink-0">See the category</a>
            </div>
            <div class="product-sheet grid-cols-2 lg:grid-cols-4">
                @foreach ($relatedProducts as $rel)
                    <x-storefront.product-card :product="$rel" :actions="false" wire:key="related-{{ $rel->id }}" />
                @endforeach
            </div>
        </section>
    @endif

    <!-- ================= STICKY PURCHASE BAR (phones and tablets) ================= -->
    @unless ($this->isSellerOnVacation)
        <div
            x-data="{ show: false }"
            x-init="const row = document.getElementById('pdp-buy-row'); if (row) { new IntersectionObserver(([entry]) => { show = ! entry.isIntersecting && entry.boundingClientRect.top < 0 }).observe(row) }"
            :class="show ? 'translate-y-0' : 'translate-y-[calc(100%+4.5rem)] pointer-events-none'"
            :aria-hidden="! show"
            class="fixed bottom-16 md:bottom-0 inset-x-0 z-30 lg:hidden bg-white/97 backdrop-blur border-t border-ink-200 px-4 py-2.5 translate-y-[calc(100%+4.5rem)] transition-transform duration-300 ease-[var(--ease-out-quint)] motion-reduce:transition-none"
        >
            <div class="flex items-center justify-between gap-3 max-w-2xl mx-auto">
                <div class="min-w-0">
                    <p class="text-xs font-semibold text-ink-700 truncate">{{ $product->title }}</p>
                    <p class="denomination text-lg leading-tight {{ $product->is_flash_sale_active ? 'text-deal-700' : 'text-ink-950' }}">৳{{ number_format($product->effective_selling_price, 0) }}</p>
                </div>
                <div class="flex items-center gap-2 shrink-0">
                    <button type="button" wire:click="addToCartRetail" wire:loading.attr="disabled" wire:target="addToCartRetail" class="btn btn-outline">Add to Cart</button>
                    <button type="button" wire:click="buyNowRetail" wire:loading.attr="disabled" wire:target="buyNowRetail" class="btn {{ $product->is_flash_sale_active ? 'btn-deal' : 'btn-primary' }}">Buy Now</button>
                </div>
            </div>
        </div>
    @endunless

    <!-- ================= FULLSCREEN GALLERY ================= -->
    @if ($showFullscreenGallery)
        <div
            class="fixed inset-0 z-50 bg-ink-950 flex flex-col"
            role="dialog"
            aria-modal="true"
            aria-label="Product photos"
            x-data
            x-trap.noscroll="true"
            @keydown.escape.window="$wire.toggleFullscreenGallery()"
            @keydown.arrow-right.window="$wire.selectImage({{ ($activeImageIndex + 1) % count($galleryImages) }})"
            @keydown.arrow-left.window="$wire.selectImage({{ ($activeImageIndex - 1 + count($galleryImages)) % count($galleryImages) }})"
        >
            <div class="flex items-center justify-between px-4 sm:px-6 h-16 text-white">
                <p class="text-sm tabular-nums">Photo {{ $activeImageIndex + 1 }} of {{ count($galleryImages) }}</p>
                <button type="button" wire:click="toggleFullscreenGallery" class="grid place-items-center w-11 h-11 rounded-md text-white hover:bg-white/10 cursor-pointer" aria-label="Close photos">
                    <svg class="w-6 h-6" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12"/></svg>
                </button>
            </div>

            <div class="flex-1 min-h-0 flex items-center justify-center px-4">
                <img src="{{ $currentMainImage }}" alt="{{ $product->title }}" class="max-h-full max-w-full object-contain"/>
            </div>

            <div class="flex items-center justify-center gap-2 overflow-x-auto px-4 py-4">
                @foreach ($galleryImages as $idx => $img)
                    <button
                        type="button"
                        wire:click="selectImage({{ $idx }})"
                        class="shrink-0 w-16 h-16 rounded-md overflow-hidden bg-white/5 transition cursor-pointer {{ $activeImageIndex === $idx ? 'ring-2 ring-white' : 'ring-1 ring-white/20 opacity-60 hover:opacity-100' }}"
                        aria-label="Show photo {{ $idx + 1 }}"
                        aria-pressed="{{ $activeImageIndex === $idx ? 'true' : 'false' }}"
                    >
                        <img src="{{ $img }}" alt="" class="w-full h-full object-contain"/>
                    </button>
                @endforeach
            </div>
        </div>
    @endif

    <!-- ================= QUOTE REQUEST (RFQ) ================= -->
    @if ($showRfqModal)
        <div
            class="fixed inset-0 z-50 overflow-y-auto bg-ink-950/60 flex items-end sm:items-center justify-center sm:p-4"
            role="dialog"
            aria-modal="true"
            aria-labelledby="rfq-heading"
            x-data
            x-trap.noscroll="true"
            @keydown.escape.window="$wire.closeRfqModal()"
        >
            <div class="relative bg-white w-full max-w-lg rounded-t-xl sm:rounded-xl p-5 sm:p-7 space-y-6 shadow-2xl max-h-[92dvh] overflow-y-auto">
                <button type="button" wire:click="closeRfqModal" class="absolute top-3 right-3 grid place-items-center w-10 h-10 rounded-md text-ink-700 hover:text-ink-950 hover:bg-ink-100 cursor-pointer" aria-label="Close">
                    <svg class="w-5 h-5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12"/></svg>
                </button>

                @if ($rfqSuccess)
                    <div class="text-center py-6 space-y-4" role="status">
                        <span class="grid place-items-center w-14 h-14 mx-auto rounded-full bg-brand-800 text-white">
                            <svg class="w-7 h-7" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7"/></svg>
                        </span>
                        <h3 id="rfq-heading" class="text-xl font-extrabold text-ink-950" style="font-stretch: 110%">RFQ Inquiry Submitted!</h3>
                        <p class="text-sm text-ink-700 max-w-sm mx-auto leading-relaxed">
                            Your custom quotation request for <strong class="text-ink-950">{{ $product->title }}</strong> has been dispatched to <strong>{{ $product->seller?->sellerProfile?->store_name }}</strong>.
                        </p>
                        <button type="button" wire:click="closeRfqModal" class="btn btn-primary">Close &amp; Continue</button>
                    </div>
                @else
                    <div class="pr-10">
                        <h2 id="rfq-heading" class="text-xl font-extrabold text-ink-950" style="font-stretch: 110%">Request Factory Quotation</h2>
                        <p class="mt-1 text-sm text-ink-600">Supplier: <strong class="text-ink-950">{{ $product->seller?->sellerProfile?->store_name }}</strong></p>
                    </div>

                    <form wire:submit="submitRfq" class="space-y-4 text-sm">
                        @if ($product->has_variations && $rfqOptionQuantities !== [])
                            {{-- WA-PRC-03: the seller quotes on, and ships, exactly these options --}}
                            <fieldset>
                                <legend class="block font-semibold text-ink-800 mb-1.5">Quantity per option (units) *</legend>
                                <div class="rounded-md ring-1 ring-ink-200 divide-y divide-ink-100">
                                    @foreach ($product->variations->where('is_active', true) as $rfqVariation)
                                        <div wire:key="rfq-option-{{ $rfqVariation->id }}" class="flex items-center justify-between gap-3 px-3 py-2">
                                            <span class="text-ink-800 min-w-0 truncate">
                                                {{ $rfqVariation->attributeValues->map(fn ($value) => $value->value)->implode(' / ') ?: $rfqVariation->sku }}
                                            </span>
                                            <input type="number" min="0" inputmode="numeric" wire:model.live.debounce.300ms="rfqOptionQuantities.{{ $rfqVariation->id }}" aria-label="Units of {{ $rfqVariation->sku }}" class="w-24 h-10 shrink-0 px-2 rounded-md border font-bold text-right tabular-nums"/>
                                        </div>
                                    @endforeach
                                </div>
                                <div class="flex justify-between mt-1.5 text-[0.8125rem] text-ink-600">
                                    <span>Leave an option at 0 if you don't need it.</span>
                                    <span>Total: <strong class="text-ink-950 tabular-nums">{{ number_format(collect($rfqOptionQuantities)->sum(fn ($quantity) => max(0, (int) $quantity))) }}</strong></span>
                                </div>
                                @error('rfqOptionQuantities') <p class="mt-1 text-[0.8125rem] font-semibold text-deal-700">{{ $message }}</p> @enderror
                            </fieldset>
                        @endif
                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                            @unless ($product->has_variations && $rfqOptionQuantities !== [])
                                <div>
                                    <label for="rfq-qty" class="block font-semibold text-ink-800 mb-1">Target Quantity (Units) *</label>
                                    <input id="rfq-qty" type="number" min="1" wire:model="rfqTargetQuantity" placeholder="e.g. 500" class="w-full h-11 px-3 rounded-md border font-bold tabular-nums"/>
                                    @error('rfqTargetQuantity') <p class="mt-1 text-[0.8125rem] font-semibold text-deal-700">{{ $message }}</p> @enderror
                                </div>
                            @endunless
                            <div>
                                <label for="rfq-price" class="block font-semibold text-ink-800 mb-1">Target Price / Unit (৳)</label>
                                <input id="rfq-price" type="number" step="0.01" wire:model="rfqTargetPrice" placeholder="Your budget in ৳" class="w-full h-11 px-3 rounded-md border font-bold tabular-nums"/>
                            </div>
                            <div>
                                <label for="rfq-name" class="block font-semibold text-ink-800 mb-1">Your Name *</label>
                                <input id="rfq-name" type="text" wire:model="rfqBuyerName" autocomplete="name" class="w-full h-11 px-3 rounded-md border"/>
                                @error('rfqBuyerName') <p class="mt-1 text-[0.8125rem] font-semibold text-deal-700">{{ $message }}</p> @enderror
                            </div>
                            <div>
                                <label for="rfq-phone" class="block font-semibold text-ink-800 mb-1">Phone Number *</label>
                                <input id="rfq-phone" type="tel" wire:model="rfqBuyerPhone" autocomplete="tel" placeholder="+88017..." class="w-full h-11 px-3 rounded-md border"/>
                                @error('rfqBuyerPhone') <p class="mt-1 text-[0.8125rem] font-semibold text-deal-700">{{ $message }}</p> @enderror
                            </div>
                            <div>
                                <label for="rfq-company" class="block font-semibold text-ink-800 mb-1">Company / Store Name</label>
                                <input id="rfq-company" type="text" wire:model="rfqCompanyName" autocomplete="organization" placeholder="e.g. Retailer or Store Name" class="w-full h-11 px-3 rounded-md border"/>
                            </div>
                            <div>
                                <label for="rfq-district" class="block font-semibold text-ink-800 mb-1">Destination District *</label>
                                <input id="rfq-district" type="text" wire:model="rfqDestinationDistrict" placeholder="e.g. Dhaka, Chittagong" class="w-full h-11 px-3 rounded-md border"/>
                            </div>
                        </div>
                        <div>
                            <label for="rfq-notes" class="block font-semibold text-ink-800 mb-1">Custom Specifications / Notes</label>
                            <textarea id="rfq-notes" rows="3" wire:model="rfqSpecifications" placeholder="Delivery timeline, custom branding, or volume packaging requirements..." class="w-full py-2.5 px-3 rounded-md border"></textarea>
                        </div>
                        <div class="pt-2 flex flex-col-reverse sm:flex-row sm:items-center sm:justify-end gap-2">
                            <button type="button" wire:click="closeRfqModal" class="btn btn-quiet">Cancel</button>
                            <button type="submit" wire:loading.attr="disabled" wire:target="submitRfq" class="btn btn-primary">Send Inquiry to Supplier</button>
                        </div>
                    </form>
                @endif
            </div>
        </div>
    @endif
</div>

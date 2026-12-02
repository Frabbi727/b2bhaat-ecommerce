<div>
    {{-- Shown to the shopper as a toast (see the storefront layout); kept here as text for screen readers and tests. --}}
    @if ($feedbackMessage)
        <p class="sr-only">{{ $feedbackMessage }}</p>
    @endif

    {{-- Shown to the shopper as a toast (see the storefront layout); kept here as text for screen readers and tests. --}}
    @if ($errorMessage)
        <p class="sr-only">{{ $errorMessage }}</p>
    @endif

    @if (!$isFiltering)
        <!-- ================= ENGRAVED FIELD: what this is, the two ways to buy, and this week's campaigns ================= -->
        <section aria-labelledby="home-hero-heading" class="relative overflow-hidden bg-brand-800 text-white">
            <div class="guilloche absolute -right-[14rem] -top-[10rem] w-[44rem] h-[44rem] sm:w-[56rem] sm:h-[56rem] text-brand-600 animate-draw pointer-events-none" aria-hidden="true"></div>
            <div class="guilloche absolute -left-[18rem] bottom-[-22rem] w-[36rem] h-[36rem] text-brand-700/60 pointer-events-none hidden lg:block" aria-hidden="true"></div>

            @php
                // With campaigns running, the banner is the display window; the pitch below it shrinks to a slim, quiet strip.
                $hasHeroBanners = $heroBanners->isNotEmpty();
                $panelTitleClass = $hasHeroBanners
                    ? 'relative block denomination text-lg leading-none text-white'
                    : 'relative block denomination text-[clamp(1.625rem,1.3rem+1.2vw,2.25rem)] leading-none text-white';
                $panelBlurbClass = $hasHeroBanners ? 'sr-only' : 'relative mt-2 block text-[0.8125rem] text-brand-200';
                $panelSerialClass = $hasHeroBanners
                    ? 'relative mt-1.5 block serial text-xs font-semibold'
                    : 'relative mt-3 block pt-2 border-t border-brand-700 serial text-xs font-semibold';
                $panelCtaClass = 'relative inline-flex items-center gap-1.5 text-sm font-bold text-white '.($hasHeroBanners ? 'mt-2' : 'mt-3');
            @endphp
            <div class="relative max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 {{ $hasHeroBanners ? 'pt-6 pb-8 sm:pt-8 sm:pb-10 gap-6' : 'pt-8 pb-10 sm:pt-10 sm:pb-12 gap-8 lg:gap-12' }} grid items-center">
                <div class="min-w-0 {{ $hasHeroBanners ? 'lg:grid lg:grid-cols-[minmax(0,1fr)_auto] lg:gap-10 lg:items-center' : '' }}">
                    <div>
                        <h1 id="home-hero-heading" class="display {{ $hasHeroBanners ? 'text-[clamp(1.375rem,1.1rem+0.9vw,1.75rem)]' : 'text-[clamp(2.125rem,1.4rem+3.2vw,3.75rem)] max-w-[14ch]' }} text-white">
                            Buy straight from the factory.
                        </h1>
                        <p class="{{ $hasHeroBanners ? 'mt-1.5 max-w-xl text-sm' : 'mt-4 max-w-md text-[1.0625rem]' }} leading-relaxed text-brand-100">
                            One piece at the shop price, or in bulk at wholesale prices. Your payment is held until the parcel reaches you.
                        </p>
                    </div>

                    <!-- The two ways to buy, set as two denomination panels -->
                    @php
                        $panelClass = 'group relative overflow-hidden block bg-brand-900 '.($hasHeroBanners ? 'px-4 py-3 lg:w-64' : 'p-4 sm:p-5');
                        $panelCorner = '<span class="guilloche absolute -right-16 -bottom-16 w-40 h-40 text-brand-700 pointer-events-none" aria-hidden="true"></span>';
                    @endphp
                    <div class="{{ $hasHeroBanners ? 'mt-5 lg:mt-0' : 'mt-7 max-w-xl' }} grid grid-cols-1 sm:grid-cols-2 gap-px bg-brand-600 ring-1 ring-brand-600 rounded-lg overflow-hidden">
                        <a href="#all-products" class="{{ $panelClass }} hover:bg-brand-950 transition-colors">
                            {!! $panelCorner !!}
                            <span class="{{ $panelTitleClass }}">Buy one piece</span>
                            <span class="{{ $panelBlurbClass }}">For your home: shop prices, delivered across Bangladesh.</span>
                            <span class="{{ $panelSerialClass }} text-brand-200">Retail · min. 1 piece</span>
                            <span class="{{ $panelCtaClass }}">
                                Start shopping
                                <svg class="w-4 h-4 transition-transform group-hover:translate-y-0.5" fill="none" stroke="currentColor" stroke-width="2.2" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M12 5v14m0 0l-5-5m5 5l5-5"/></svg>
                            </span>
                        </a>
                        @if ($isWholesaleUser)
                            <a href="{{ route('catalog.index', ['channel' => 'wholesale']) }}#all-products" class="{{ $panelClass }} hover:bg-brand-950 transition-colors">
                                {!! $panelCorner !!}
                                <span class="{{ $panelTitleClass }}">Buy in bulk</span>
                                <span class="{{ $panelBlurbClass }}">Wholesale prices are on for your account. Buy more to pay less per piece.</span>
                                <span class="{{ $panelSerialClass }} text-foil">Wholesale · on for your account</span>
                                <span class="{{ $panelCtaClass }}">See wholesale products</span>
                            </a>
                        @elseif ($isWholesalePending)
                            <div class="{{ $panelClass }}">
                                {!! $panelCorner !!}
                                <span class="{{ $panelTitleClass }}">Buy in bulk</span>
                                <span class="{{ $panelBlurbClass }}">Your wholesale application is under review. Until it is approved you see shop prices. Wholesale prices appear here as soon as it is.</span>
                                <span class="{{ $panelSerialClass }} text-brand-200">Wholesale · application under review</span>
                            </div>
                        @else
                            <a href="{{ route('wholesale.upgrade') }}" class="{{ $panelClass }} hover:bg-brand-950 transition-colors">
                                {!! $panelCorner !!}
                                <span class="{{ $panelTitleClass }}">Buy in bulk</span>
                                <span class="{{ $panelBlurbClass }}">Buying for a business? Get lower prices when you buy in bulk, once your trade licence is checked.</span>
                                <span class="{{ $panelSerialClass }} text-brand-200">Wholesale · minimum set by each factory</span>
                                <span class="{{ $panelCtaClass }} underline decoration-white/40 underline-offset-4 group-hover:decoration-white">Apply for wholesale prices</span>
                            </a>
                        @endif
                    </div>
                </div>

                @if ($hasHeroBanners)
                    <!-- Campaign plate: admin banners inside an engraved frame -->
                    <div
                        x-data="{
                            active: 0,
                            touchX: 0,
                            total: {{ $heroBanners->count() }},
                            timer: null,
                            start() {
                                if (this.total < 2 || window.matchMedia('(prefers-reduced-motion: reduce)').matches) { return; }
                                clearInterval(this.timer);
                                this.timer = setInterval(() => { this.next() }, 6000);
                            },
                            stop() {
                                clearInterval(this.timer);
                            },
                            next() {
                                this.active = (this.active + 1) % this.total;
                            },
                            prev() {
                                this.active = (this.active - 1 + this.total) % this.total;
                            }
                        }"
                        x-init="start()"
                        @mouseenter="stop()"
                        @mouseleave="start()"
                        @focusin="stop()"
                        @touchstart.passive="touchX = $event.touches[0].clientX; stop()"
                        @touchend="const dx = $event.changedTouches[0].clientX - touchX; if (Math.abs(dx) > 40) { dx < 0 ? next() : prev() } start()"
                        @keydown.arrow-right="next()"
                        @keydown.arrow-left="prev()"
                        class="relative order-first min-w-0 p-2 sm:p-2.5 rounded-xl bg-brand-900/70 ring-1 ring-brand-600"
                        role="region"
                        aria-roledescription="carousel"
                        aria-label="Campaigns"
                    >
                        <div class="relative aspect-[4/3] sm:aspect-[16/9] lg:aspect-[21/9] rounded-lg overflow-hidden bg-brand-950 ring-1 ring-white/10">
                            @foreach ($heroBanners as $index => $banner)
                                <div
                                    x-show="active === {{ $index }}"
                                    @if ($index !== 0) x-cloak @endif
                                    x-transition:enter="transition ease-out duration-700"
                                    x-transition:enter-start="opacity-0 scale-[1.03]"
                                    x-transition:enter-end="opacity-100 scale-100"
                                    x-transition:leave="transition ease-in duration-300"
                                    x-transition:leave-start="opacity-100"
                                    x-transition:leave-end="opacity-0"
                                    class="absolute inset-0"
                                    role="group"
                                    aria-roledescription="slide"
                                    aria-label="{{ $index + 1 }} of {{ $heroBanners->count() }}"
                                >
                                    <!-- The photo is the whole plate: nothing sits on top of it -->
                                    <a href="{{ $banner->link_url }}" tabindex="-1" class="block w-full h-full">
                                        <picture class="block w-full h-full">
                                            @if ($banner->mobile_image_src)
                                                <source media="(max-width: 639px)" srcset="{{ $banner->mobile_image_src }}">
                                            @endif
                                            <img
                                                src="{{ $banner->desktop_image_src }}"
                                                alt="{{ $banner->title }}"
                                                class="w-full h-full object-cover object-center"
                                                loading="{{ $index === 0 ? 'eager' : 'lazy' }}"
                                                @if ($index === 0) fetchpriority="high" @endif
                                            />
                                        </picture>
                                    </a>
                                </div>
                            @endforeach
                        </div>

                        <!-- Caption strip: lives in the frame below the photo; captions share one grid cell so the height never jumps -->
                        <div class="grid pt-3 sm:pt-4 px-1 sm:px-2">
                            @foreach ($heroBanners as $index => $banner)
                                <div
                                    class="[grid-area:1/1] flex flex-col sm:flex-row sm:items-end sm:justify-between gap-3 sm:gap-6 text-white transition-opacity duration-500 {{ $index !== 0 ? 'invisible opacity-0' : '' }}"
                                    :class="{ 'invisible opacity-0': active !== {{ $index }} }"
                                >
                                    <div class="min-w-0">
                                        @if ($banner->badge_text)
                                            <span class="stamp bg-foil text-ink-950 mb-2">{{ $banner->badge_text }}</span>
                                        @endif
                                        <h2 class="text-base sm:text-xl font-extrabold leading-snug line-clamp-2 text-balance" style="font-stretch: 112%">{{ $banner->title }}</h2>
                                        @if ($banner->subtitle)
                                            <p class="hidden sm:block mt-0.5 text-sm text-brand-200/80 line-clamp-1">{{ $banner->subtitle }}</p>
                                        @endif
                                    </div>
                                    <a href="{{ $banner->link_url }}" class="btn btn-sm shrink-0 self-start sm:self-auto bg-white text-ink-950 hover:bg-brand-100">
                                        {{ $banner->button_text ?? 'Shop Now' }}
                                    </a>
                                </div>
                            @endforeach
                        </div>

                        @if ($heroBanners->count() > 1)
                            <div class="flex items-center justify-between gap-3 pt-2.5 px-1">
                                <div class="flex items-center gap-1.5">
                                    @foreach ($heroBanners as $index => $banner)
                                        <button
                                            @click="active = {{ $index }}"
                                            type="button"
                                            class="h-1.5 rounded-full transition-all duration-500 cursor-pointer"
                                            :class="active === {{ $index }} ? 'w-8 bg-white' : 'w-3 bg-white/35 hover:bg-white/70'"
                                            :aria-current="active === {{ $index }}"
                                            aria-label="Show campaign {{ $index + 1 }}"
                                        ></button>
                                    @endforeach
                                </div>
                                <div class="flex items-center gap-1">
                                    <button @click="prev()" type="button" class="grid place-items-center w-9 h-9 rounded-md text-white hover:bg-white/10 cursor-pointer" aria-label="Previous campaign">
                                        <svg class="w-5 h-5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M15 19l-7-7 7-7"/></svg>
                                    </button>
                                    <button @click="next()" type="button" class="grid place-items-center w-9 h-9 rounded-md text-white hover:bg-white/10 cursor-pointer" aria-label="Next campaign">
                                        <svg class="w-5 h-5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M9 5l7 7-7 7"/></svg>
                                    </button>
                                </div>
                            </div>
                        @endif
                    </div>
                @endif
            </div>
            @if ($categories->isNotEmpty())
                <!-- The field's bottom band: the sector cells below hang from this edge -->
                <div class="relative max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 pb-4 pt-2 flex items-end justify-between gap-4 border-t border-brand-600/70">
                    <h2 id="home-categories-heading" class="pt-4 text-xl sm:text-2xl font-extrabold text-white" style="font-stretch: 118%">Browse by Industry Sector</h2>
                    <a href="#all-products" class="shrink-0 text-sm font-bold text-white underline underline-offset-4 decoration-white/40 hover:decoration-white">All products</a>
                </div>
            @endif
        </section>

        <!-- ================= CATEGORIES: a ruled row of picture cells ================= -->
        @if ($categories->isNotEmpty())
            <section aria-labelledby="home-categories-heading" class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">

                @php
                    $homeCategories = $categories->take(6);
                    $categoryColumns = [1 => 'lg:grid-cols-1', 2 => 'lg:grid-cols-2', 3 => 'lg:grid-cols-3', 4 => 'lg:grid-cols-4', 5 => 'lg:grid-cols-5', 6 => 'lg:grid-cols-6'][$homeCategories->count()];
                @endphp
                <div class="grid grid-cols-2 {{ $homeCategories->count() % 3 === 0 ? 'sm:grid-cols-3' : 'sm:grid-cols-2' }} {{ $categoryColumns }} border-l border-ink-200 bg-white">
                    @foreach ($homeCategories as $cat)
                        <button
                            type="button"
                            wire:click="selectCategory({{ $cat->id }})"
                            class="group flex flex-col text-left p-3 sm:p-4 border-r border-b border-ink-200 hover:bg-ink-50 transition-colors cursor-pointer"
                        >
                            <span class="block aspect-[5/4] lg:aspect-[16/10] w-full rounded-md overflow-hidden bg-brand-50">
                                @if ($cat->icon_url)
                                    <img src="{{ $cat->icon_url }}" alt="" class="w-full h-full object-cover transition duration-700 ease-[var(--ease-out-quint)] group-hover:scale-[1.05]" loading="lazy"/>
                                @else
                                    <span class="relative grid place-items-center w-full h-full text-brand-200 overflow-hidden">
                                        <span class="guilloche absolute inset-[-30%]" aria-hidden="true"></span>
                                        <span class="relative text-3xl font-extrabold text-brand-800" style="font-stretch: 125%" aria-hidden="true">{{ mb_substr($cat->name, 0, 1) }}</span>
                                    </span>
                                @endif
                            </span>
                            <span class="mt-3 block text-[0.9375rem] font-bold leading-snug text-ink-950 line-clamp-2 group-hover:underline decoration-ink-300">{{ $cat->name }}</span>
                            <span class="mt-0.5 block lot-line">
                                {{ $cat->children->isNotEmpty() ? $cat->children->count().' '.str('sub-category')->plural($cat->children->count()) : 'Shop now' }}
                            </span>
                        </button>
                    @endforeach
                </div>
            </section>
        @endif

        <!-- ================= FLASH SALE: the deal-ink field ================= -->
        @if ($flashSaleProducts->isNotEmpty() && isset($activeFlashSale) && $activeFlashSale)
            <section id="flash-sales" aria-labelledby="home-flash-heading" class="scroll-mt-32 mt-12 sm:mt-16 relative overflow-hidden bg-deal-800 text-white">
                <div class="guilloche absolute -left-40 -bottom-56 w-[34rem] h-[34rem] text-deal-700 pointer-events-none" aria-hidden="true"></div>
                <div class="relative max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 py-10 sm:py-12 lg:grid lg:grid-cols-[17rem_1fr] lg:gap-10">
                    <div class="flex flex-col gap-5 mb-6 lg:mb-0">
                        <div>
                            <h2 id="home-flash-heading" class="display text-[clamp(1.75rem,1.3rem+1.8vw,2.5rem)] text-white">{{ $activeFlashSale->name }}</h2>
                            <span class="mt-2 inline-flex items-center gap-1.5 text-[0.8125rem] font-bold text-deal-100">
                                <span class="w-2 h-2 rounded-full bg-white animate-pulse" aria-hidden="true"></span>
                                Live now
                            </span>
                            @if ($activeFlashSale->description)
                                <p class="mt-2 text-sm text-deal-100">{{ $activeFlashSale->description }}</p>
                            @endif
                        </div>
                        <x-storefront.flash-countdown :ends-at="$activeFlashSale->ends_at" label="Ends in:" />
                        <a href="{{ isset($liveCampaignsCount) && $liveCampaignsCount > 1 ? route('flash-sales.index') : route('flash-sales.show', $activeFlashSale->slug) }}" class="self-start btn btn-sm bg-white text-deal-800 hover:bg-deal-50">
                            {{ isset($liveCampaignsCount) && $liveCampaignsCount > 1 ? 'See all '.$liveCampaignsCount.' flash sales' : 'See every deal' }}
                        </a>
                    </div>

                    <div class="product-sheet grid-cols-2 md:grid-cols-3 !border-deal-700 [&>*]:!border-deal-700 rounded-lg overflow-hidden">
                        @foreach ($flashSaleProducts as $product)
                            <x-storefront.product-card
                                :product="$product"
                                :wishlisted="in_array($product->id, $userWishlistIds)"
                                :flash="true"
                                :remaining-units="$flashDealStock[$product->id]['remaining'] ?? null"
                                :stock-limit="$flashDealStock[$product->id]['limit'] ?? null"
                                wire:key="flash-{{ $product->id }}"
                            />
                        @endforeach
                    </div>
                </div>
            </section>
        @endif

        <!-- ================= FEATURED ================= -->
        @if ($featuredProducts->isNotEmpty())
            <section aria-labelledby="home-featured-heading" class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 pt-12 sm:pt-16">
                <div class="section-head">
                    <div>
                        <h2 id="home-featured-heading" class="section-title">Featured Products</h2>
                        <p class="mt-1 text-sm text-ink-600">Picked by our team from verified sellers.</p>
                    </div>
                    <a href="#all-products" class="text-link text-sm shrink-0">All products</a>
                </div>

                <div class="product-sheet grid-cols-2 lg:grid-cols-4">
                    @foreach ($featuredProducts as $item)
                        <x-storefront.product-card
                            :product="$item"
                            :wishlisted="in_array($item->id, $userWishlistIds)"
                            :wholesale-view="$isWholesaleUser"
                            wire:key="featured-{{ $item->id }}"
                        />
                    @endforeach
                </div>
            </section>
        @endif

        <!-- ================= PROMOTIONAL BANNERS ================= -->
        @if ($promoStripBanners->isNotEmpty())
            <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 pt-12 sm:pt-16 grid grid-cols-1 md:grid-cols-{{ min(2, $promoStripBanners->count()) }} gap-4">
                @foreach ($promoStripBanners as $banner)
                    <a href="{{ $banner->link_url }}" class="group relative block rounded-lg overflow-hidden bg-ink-950">
                        <img src="{{ $banner->desktop_image_src }}" alt="{{ $banner->title }}" class="w-full h-44 sm:h-52 object-cover opacity-90 transition duration-700 ease-[var(--ease-out-quint)] group-hover:scale-[1.03] group-hover:opacity-100" loading="lazy">
                        <div class="absolute left-0 bottom-0 m-3 px-4 py-3 rounded-md bg-ink-950/92 text-white max-w-[calc(100%-1.5rem)]">
                            @if ($banner->badge_text)
                                <span class="stamp stamp-deal mb-1.5">{{ $banner->badge_text }}</span>
                            @endif
                            <h3 class="text-base font-extrabold leading-tight" style="font-stretch: 112%">{{ $banner->title }}</h3>
                            @if ($banner->subtitle)
                                <p class="text-[0.8125rem] text-ink-300 line-clamp-1">{{ $banner->subtitle }}</p>
                            @endif
                        </div>
                    </a>
                @endforeach
            </div>
        @endif

        <!-- ================= THE FACTORIES BEHIND THE PRODUCTS: a register, not a row of cards ================= -->
        @if ($featuredSellers->isNotEmpty())
            <section aria-labelledby="home-factories-heading" class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 pt-12 sm:pt-16">
                <div class="section-head">
                    <div>
                        <h2 id="home-factories-heading" class="section-title">Verified Factories &amp; Direct Importers</h2>
                        <p class="mt-1 text-sm text-ink-600">Each one is checked against its Bangladeshi trade licence before it can sell.</p>
                    </div>
                    <a href="{{ route('seller.register') }}" class="text-link text-sm shrink-0 hidden sm:inline">Sell your products here</a>
                </div>

                <ul class="grid grid-cols-1 md:grid-cols-2 border-t border-ink-200 md:gap-x-10">
                    @foreach ($featuredSellers as $sellerProfile)
                        <li class="border-b border-ink-200">
                            <a href="{{ route('store.show', $sellerProfile->store_slug) }}" class="group flex items-center gap-4 py-4 -mx-2 px-2 rounded-md hover:bg-white transition-colors">
                                <span class="relative grid place-items-center w-12 h-12 shrink-0 rounded-full bg-brand-800 text-white overflow-hidden" aria-hidden="true">
                                    <span class="guilloche absolute inset-[-40%] text-brand-600"></span>
                                    <span class="relative text-lg font-extrabold uppercase" style="font-stretch: 125%">{{ mb_substr($sellerProfile->store_name, 0, 1) }}</span>
                                </span>
                                <span class="min-w-0 flex-1">
                                    <span class="flex items-center gap-2 min-w-0">
                                        <span class="text-[0.9375rem] font-bold text-ink-950 truncate group-hover:underline decoration-ink-300">{{ $sellerProfile->store_name }}</span>
                                        <span class="seal shrink-0">
                                            <svg class="w-3 h-3" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path fill-rule="evenodd" d="M16.7 5.3a1 1 0 010 1.4l-8 8a1 1 0 01-1.4 0l-4-4a1 1 0 011.4-1.4L8 12.58l7.3-7.3a1 1 0 011.4 0z" clip-rule="evenodd"/></svg>
                                            Verified
                                        </span>
                                    </span>
                                    <span class="mt-1 flex flex-wrap gap-x-3 lot-line">
                                        <span>{{ $sellerProfile->products_count }} {{ str('product')->plural($sellerProfile->products_count) }}</span>
                                        @if ($sellerProfile->trade_license_number)
                                            <span>Licence {{ $sellerProfile->trade_license_number }}</span>
                                        @endif
                                    </span>
                                </span>
                                <svg class="w-5 h-5 shrink-0 text-ink-400 transition-transform group-hover:translate-x-0.5 group-hover:text-ink-900" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M9 5l7 7-7 7"/></svg>
                            </a>
                        </li>
                    @endforeach
                </ul>
            </section>
        @endif
    @endif

    <!-- ================= FULL CATALOG & FILTERING ================= -->
    @php
        $activeFilterCount = (int) ! is_null($selectedCategoryId)
            + (int) ! is_null($selectedBrandId)
            + (int) ($channelFilter !== 'all')
            + (int) (! is_null($minPrice) || ! is_null($maxPrice))
            + (int) $onlyFlashSale
            + (int) $inStockOnly
            + (int) $verifiedSupplierOnly;

        $activeCat = $selectedCategoryId
            ? ($categories->firstWhere('id', $selectedCategoryId) ?? $categories->flatMap->children->firstWhere('id', $selectedCategoryId))
            : null;
        $activeCatParent = $activeCat && $activeCat->parent_id ? $categories->firstWhere('id', $activeCat->parent_id) : null;
        $subcategoryRail = $activeCatParent?->children ?? $activeCat?->children ?? collect();
        $activeBrand = $selectedBrandId ? $brands->firstWhere('id', $selectedBrandId) : null;
        $catalogLoadingTargets = 'sort,offerId,selectedCategoryId,selectedBrandId,channelFilter,minPrice,maxPrice,onlyFlashSale,inStockOnly,verifiedSupplierOnly,selectCategory,selectBrand,resetFilters,search,gotoPage,nextPage,previousPage';
    @endphp

    <section
        id="all-products"
        aria-labelledby="all-products-heading"
        class="scroll-mt-32 max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 {{ $isFiltering ? 'pt-6 sm:pt-8' : 'pt-12 sm:pt-16' }}"
        x-data="{ filtersOpen: false, catQuery: '', brandQuery: '' }"
        @keydown.escape.window="filtersOpen = false"
    >
        @if ($isFiltering)
            <nav aria-label="Breadcrumb" class="mb-3 text-[0.8125rem] text-ink-600">
                <ol class="flex flex-wrap items-center gap-1.5">
                    <li><a href="{{ route('catalog.index') }}" class="hover:text-ink-950 hover:underline">Home</a></li>
                    @if ($activeCatParent)
                        <li aria-hidden="true" class="text-ink-400">/</li>
                        <li><button type="button" wire:click="$set('selectedCategoryId', {{ $activeCatParent->id }})" class="hover:text-ink-950 hover:underline cursor-pointer">{{ $activeCatParent->name }}</button></li>
                    @endif
                    <li aria-hidden="true" class="text-ink-400">/</li>
                    <li aria-current="page" class="font-semibold text-ink-900 truncate max-w-[16rem]">
                        @if ($search) Search @elseif ($selectedOffer) Mix &amp; Match @elseif ($activeCat) {{ $activeCat->name }} @else Products @endif
                    </li>
                </ol>
            </nav>
        @endif

        <!-- Heading & toolbar -->
        <div class="section-head flex-wrap">
            <div class="min-w-0">
                <h2 id="all-products-heading" class="section-title">
                    @if ($search)
                        Results for &ldquo;{{ $search }}&rdquo;
                    @elseif ($selectedOffer)
                        {{ $selectedOffer->name }}
                    @elseif ($activeCat)
                        {{ $activeCat->name }}
                    @else
                        {{ $isFiltering ? 'Search results' : 'All products' }}
                    @endif
                </h2>
                <p class="mt-1 text-sm text-ink-600">
                    <span class="tabular-nums font-bold text-ink-900">{{ number_format($products->total()) }}</span>
                    {{ str('product')->plural($products->total()) }} available
                </p>
            </div>

            <div class="flex items-center gap-2">
                <button
                    type="button"
                    @click="filtersOpen = true"
                    class="btn btn-outline"
                    aria-haspopup="dialog"
                    :aria-expanded="filtersOpen"
                >
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M4 6h16M7 12h10M10 18h4"/></svg>
                    <span>Filters</span>
                    @if ($activeFilterCount > 0)
                        <span class="grid place-items-center min-w-5 h-5 px-1 rounded-full bg-brand-800 text-white text-[11px] font-bold tabular-nums">{{ $activeFilterCount }}</span>
                    @endif
                </button>

                <label for="catalog-sort" class="sr-only">Sort products</label>
                <div class="relative">
                    <select
                        id="catalog-sort"
                        wire:model.live="sort"
                        class="appearance-none h-11 pl-3.5 pr-10 text-sm font-semibold text-ink-900 bg-white border rounded-lg hover:border-ink-900 cursor-pointer"
                    >
                        <option value="newest">Newest first</option>
                        <option value="popularity">Most popular</option>
                        <option value="price_asc">Price: low to high</option>
                        <option value="price_desc">Price: high to low</option>
                        <option value="discount">Biggest discount</option>
                    </select>
                    <svg class="absolute right-3 top-1/2 -translate-y-1/2 w-4 h-4 text-ink-600 pointer-events-none" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M19 9l-7 7-7-7"/></svg>
                </div>
            </div>
        </div>

        <!-- Sub-categories of the chosen category: one tap to narrow down -->
        @if ($subcategoryRail->isNotEmpty())
            @php $railParent = $activeCatParent ?? $activeCat; @endphp
            <div class="cell-strip mb-5 border-y border-ink-200 bg-white -mx-4 sm:mx-0" role="list" aria-label="Sub-categories">
                <button
                    type="button"
                    role="listitem"
                    wire:click="$set('selectedCategoryId', {{ $railParent->id }})"
                    class="cell cursor-pointer {{ $selectedCategoryId === $railParent->id ? 'is-active' : '' }}"
                    @if ($selectedCategoryId === $railParent->id) aria-current="true" @endif
                >
                    All {{ $railParent->name }}
                </button>
                @foreach ($subcategoryRail as $sub)
                    <button
                        type="button"
                        role="listitem"
                        wire:click="$set('selectedCategoryId', {{ $sub->id }})"
                        @if ($selectedCategoryId === $sub->id) x-init="$el.parentElement.scrollLeft = $el.offsetLeft - $el.parentElement.offsetLeft - 16" aria-current="true" @endif
                        class="cell cursor-pointer {{ $selectedCategoryId === $sub->id ? 'is-active' : '' }}"
                    >
                        {{ $sub->name }}
                    </button>
                @endforeach
            </div>
        @endif

        <!-- Mix & Match offers in the chosen category: one line per seller offer -->
        @if ($categoryOffers->isNotEmpty())
            <div class="mb-5 px-4 py-3 rounded-lg bg-brand-50 ring-1 ring-brand-100 space-y-2" role="note" aria-label="Mix & Match offers">
                @foreach ($categoryOffers as $categoryOffer)
                    @php $firstTier = $categoryOffer->tiers->first(); @endphp
                    <a href="{{ route('catalog.index', ['offer' => $categoryOffer->id]) }}" wire:key="category-offer-{{ $categoryOffer->id }}" class="flex items-start gap-2.5 text-sm font-semibold text-brand-900 hover:underline">
                        <span class="stamp stamp-brand shrink-0">Mix &amp; Match</span>
                        <span>{{ $categoryOffer->seller?->sellerProfile?->store_name ?? $categoryOffer->seller?->name }}: mix any eligible {{ $categoryOffer->category?->name }} products — {{ $firstTier->min_quantity }}+ get {{ \App\Services\Promotions\MixMatchPricing::formatPercent($firstTier->discount_percent) }}% off</span>
                    </a>
                @endforeach
            </div>
        @endif

        @if ($selectedOffer)
            @php
                $selectedOffer->loadMissing(['tiers', 'seller.sellerProfile']);
                $selectedOfferGroup = collect(app(\App\Services\Cart\CartSessionService::class)->offerGroups())->firstWhere('offer_id', $selectedOffer->id);
                $selectedOfferProgress = $selectedOfferGroup
                    ? ($selectedOfferGroup['next_min_quantity'] ? min(100, (int) round(100 * $selectedOfferGroup['quantity'] / $selectedOfferGroup['next_min_quantity'])) : 100)
                    : 0;
            @endphp
            <div class="mb-6 p-4 sm:p-5 rounded-lg bg-white ring-1 ring-ink-200 space-y-4">
                <div class="flex flex-wrap items-start justify-between gap-3">
                    <div class="min-w-0">
                        <div class="flex flex-wrap items-center gap-2">
                            <span class="stamp stamp-brand">Mix &amp; Match</span>
                            <h2 class="text-base font-bold text-ink-950">{{ $selectedOffer->name }}</h2>
                            <span class="text-[0.8125rem] text-ink-600">by {{ $selectedOffer->seller?->sellerProfile?->store_name ?? $selectedOffer->seller?->name }}</span>
                        </div>
                        @if (filled($selectedOffer->description))
                            <p class="mt-1.5 text-sm text-ink-700">{{ $selectedOffer->description }}</p>
                        @else
                            <p class="mt-1.5 text-sm text-ink-700">Mix any of the products below in your cart to unlock these discounts together.</p>
                        @endif
                    </div>

                    <ol class="flex flex-wrap items-stretch border-l border-ink-200" aria-label="Discount steps">
                        @foreach ($selectedOffer->tiers as $offerTier)
                            @php $offerTierReached = $selectedOfferGroup && $selectedOfferGroup['quantity'] >= $offerTier->min_quantity; @endphp
                            <li class="px-3 py-1.5 border-y border-r text-xs font-bold tabular-nums {{ $offerTierReached ? 'bg-brand-800 text-white border-brand-800' : 'bg-white text-ink-900 border-ink-200' }}">
                                {{ $offerTier->min_quantity }}+ pcs: {{ \App\Services\Promotions\MixMatchPricing::formatPercent($offerTier->discount_percent) }}% off
                            </li>
                        @endforeach
                    </ol>
                </div>

                @if ($selectedOfferGroup)
                    <div class="pt-3 border-t border-ink-100 flex flex-wrap items-center justify-between gap-3">
                        <div class="flex-1 min-w-[220px] space-y-1.5">
                            <div class="w-full bg-ink-100 rounded-full h-1.5 overflow-hidden">
                                <div class="h-1.5 rounded-full transition-all duration-500 {{ $selectedOfferGroup['next_min_quantity'] ? 'bg-brand-700' : 'bg-emerald-600' }}" style="width: {{ $selectedOfferProgress }}%"></div>
                            </div>
                            <p class="text-[0.8125rem] font-semibold {{ $selectedOfferGroup['next_min_quantity'] ? 'text-ink-900' : 'text-emerald-800' }} tabular-nums">
                                @if ($selectedOfferGroup['next_min_quantity'])
                                    In cart: {{ $selectedOfferGroup['quantity'] }} pcs · Add {{ $selectedOfferGroup['units_to_next'] }} more to get {{ \App\Services\Promotions\MixMatchPricing::formatPercent($selectedOfferGroup['next_percent']) }}% off
                                @else
                                    In cart: {{ $selectedOfferGroup['quantity'] }} pcs · Top discount unlocked ({{ \App\Services\Promotions\MixMatchPricing::formatPercent($selectedOfferGroup['percent']) }}% off)
                                @endif
                            </p>
                        </div>
                        <a href="{{ route('cart.index') }}" class="btn btn-sm btn-primary shrink-0">View cart</a>
                    </div>
                @endif
            </div>
        @endif

        <!-- Active filters: each one removable on its own -->
        @if ($isFiltering)
            <div class="mb-5 flex flex-wrap items-center gap-2 text-[0.8125rem]">
                <span class="text-ink-600 mr-0.5">Showing:</span>
                @if ($selectedOffer)
                    <x-storefront.filter-chip wire:click="$set('offerId', null)">Mix &amp; Match: {{ $selectedOffer->name }}</x-storefront.filter-chip>
                @endif
                @if ($search)
                    <x-storefront.filter-chip wire:click="$set('search', '')">Search: {{ $search }}</x-storefront.filter-chip>
                @endif
                @if ($activeCat)
                    <x-storefront.filter-chip wire:click="$set('selectedCategoryId', null)">{{ $activeCat->name }}</x-storefront.filter-chip>
                @endif
                @if ($activeBrand)
                    <x-storefront.filter-chip wire:click="$set('selectedBrandId', null)">{{ $activeBrand->name }}</x-storefront.filter-chip>
                @endif
                @if ($channelFilter !== 'all')
                    <x-storefront.filter-chip wire:click="$set('channelFilter', 'all')">{{ $channelFilter === 'wholesale' ? 'Wholesale' : 'Retail' }}</x-storefront.filter-chip>
                @endif
                @if (! is_null($minPrice) || ! is_null($maxPrice))
                    <x-storefront.filter-chip wire:click="$set('minPrice', null); $set('maxPrice', null)">৳{{ number_format((float) ($minPrice ?? 0)) }} – {{ $maxPrice ? '৳'.number_format((float) $maxPrice) : 'any' }}</x-storefront.filter-chip>
                @endif
                @if ($onlyFlashSale)
                    <x-storefront.filter-chip wire:click="$set('onlyFlashSale', false)">Flash Sale</x-storefront.filter-chip>
                @endif
                @if ($inStockOnly)
                    <x-storefront.filter-chip wire:click="$set('inStockOnly', false)">In Stock Only</x-storefront.filter-chip>
                @endif
                @if ($verifiedSupplierOnly)
                    <x-storefront.filter-chip wire:click="$set('verifiedSupplierOnly', false)">Verified Suppliers</x-storefront.filter-chip>
                @endif
                <button type="button" wire:click="resetFilters" class="h-9 px-2 font-semibold text-ink-700 hover:text-ink-950 underline underline-offset-4 cursor-pointer">
                    Clear all
                </button>
            </div>
        @endif

        <!-- Product grid -->
        @if ($products->isEmpty())
            <div class="relative overflow-hidden py-16 px-6 text-center rounded-lg bg-white ring-1 ring-ink-200">
                <div class="guilloche absolute left-1/2 -translate-x-1/2 -top-40 w-[28rem] h-[28rem] text-ink-100 pointer-events-none" aria-hidden="true"></div>
                <div class="relative">
                    <h3 class="text-lg font-extrabold text-ink-950" style="font-stretch: 112%">No products match your criteria</h3>
                    <p class="mt-2 text-sm text-ink-600 max-w-sm mx-auto">Try a shorter search, a wider price range, or remove a filter.</p>
                    <div class="mt-6 flex flex-wrap justify-center gap-2">
                        <button type="button" wire:click="resetFilters" class="btn btn-primary">Reset All Filters</button>
                        <a href="{{ route('catalog.index') }}" class="btn btn-outline">Back to the home page</a>
                    </div>
                </div>
            </div>
        @else
            <div class="relative">
                <div
                    class="product-sheet grid-cols-2 md:grid-cols-3 lg:grid-cols-4 transition-opacity duration-200"
                    wire:loading.class="opacity-50 pointer-events-none"
                    wire:target="{{ $catalogLoadingTargets }}"
                >
                    @foreach ($products as $item)
                        <x-storefront.product-card
                            :product="$item"
                            :wishlisted="in_array($item->id, $userWishlistIds)"
                            :wholesale-view="$isWholesaleUser"
                            wire:key="catalog-{{ $item->id }}"
                        />
                    @endforeach
                </div>
                <div wire:loading.flex wire:target="{{ $catalogLoadingTargets }}" class="absolute inset-x-0 top-24 justify-center pointer-events-none">
                    <span class="inline-flex items-center gap-2 h-10 px-4 rounded-full bg-ink-950 text-white text-[0.8125rem] font-semibold shadow-lg">
                        <span class="w-4 h-4 rounded-full border-2 border-white/30 border-t-white animate-spin" aria-hidden="true"></span>
                        Updating products
                    </span>
                </div>
            </div>

            <div class="mt-8">
                {{ $products->links() }}
            </div>
        @endif

        <!-- ================= FILTER PANEL (drawer on desktop, bottom sheet on phones) ================= -->
        <div x-show="filtersOpen" x-cloak class="fixed inset-0 z-50" role="dialog" aria-modal="true" aria-labelledby="filters-heading">
            <div
                x-show="filtersOpen"
                x-transition.opacity.duration.200ms
                @click="filtersOpen = false"
                class="absolute inset-0 bg-ink-950/45"
            ></div>

            <div
                x-show="filtersOpen"
                x-trap.noscroll="filtersOpen"
                x-transition:enter="transition ease-out duration-300"
                x-transition:enter-start="translate-y-full sm:translate-y-0 sm:translate-x-full"
                x-transition:enter-end="translate-y-0 sm:translate-x-0"
                x-transition:leave="transition ease-in duration-200"
                x-transition:leave-start="translate-y-0 sm:translate-x-0"
                x-transition:leave-end="translate-y-full sm:translate-y-0 sm:translate-x-full"
                class="absolute inset-x-0 bottom-0 max-h-[88dvh] rounded-t-xl sm:inset-y-0 sm:left-auto sm:right-0 sm:max-h-none sm:w-full sm:max-w-sm sm:rounded-none bg-white shadow-2xl flex flex-col"
            >
                <div class="sm:hidden mx-auto mt-2 w-10 h-1 rounded-full bg-ink-300" aria-hidden="true"></div>
                <div class="flex items-center justify-between px-5 py-4 border-b border-ink-200">
                    <h2 id="filters-heading" class="text-lg font-extrabold text-ink-950" style="font-stretch: 115%">Filters</h2>
                    <button type="button" @click="filtersOpen = false" class="grid place-items-center w-10 h-10 rounded-md text-ink-700 hover:bg-ink-100 hover:text-ink-950 cursor-pointer" aria-label="Close filters">
                        <svg class="w-5 h-5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12"/></svg>
                    </button>
                </div>

                <div class="flex-1 overflow-y-auto overscroll-contain px-5 divide-y divide-ink-100">
                    <fieldset class="py-5">
                        <legend class="text-sm font-bold text-ink-950">Category</legend>
                        <label for="filter-category-search" class="sr-only">Find a category</label>
                        <div class="relative mt-3">
                            <svg class="absolute left-3 top-1/2 -translate-y-1/2 w-4 h-4 text-ink-500 pointer-events-none" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M21 21l-4.35-4.35M17 10.5a6.5 6.5 0 11-13 0 6.5 6.5 0 0113 0z"/></svg>
                            <input id="filter-category-search" type="search" x-model="catQuery" placeholder="Find a category" autocomplete="off" class="w-full h-11 pl-9 pr-3 text-sm rounded-md border"/>
                        </div>
                        <ul class="mt-2 max-h-56 overflow-y-auto -mx-1 px-1 space-y-0.5 text-sm">
                            <li x-show="!catQuery">
                                <button type="button" wire:click="$set('selectedCategoryId', null)" class="w-full flex items-center justify-between gap-2 min-h-10 px-3 rounded-md text-left transition-colors cursor-pointer {{ is_null($selectedCategoryId) ? 'bg-brand-50 text-brand-900 font-semibold' : 'text-ink-800 hover:bg-ink-50' }}">
                                    All Categories
                                </button>
                            </li>
                            @foreach ($categories as $cat)
                                @foreach (collect([$cat])->concat($cat->children) as $option)
                                    @php $isChild = $option->parent_id !== null; @endphp
                                    <li x-show="!catQuery || @js(mb_strtolower($option->name)).includes(catQuery.toLowerCase().trim())">
                                        <button
                                            type="button"
                                            wire:click="$set('selectedCategoryId', {{ $option->id }})"
                                            class="w-full flex items-center justify-between gap-2 min-h-10 pr-3 rounded-md text-left transition-colors cursor-pointer {{ $isChild ? 'pl-7 text-[0.8125rem]' : 'pl-3 font-semibold' }} {{ $selectedCategoryId === $option->id ? 'bg-brand-50 text-brand-900 font-semibold' : 'text-ink-800 hover:bg-ink-50' }}"
                                            aria-pressed="{{ $selectedCategoryId === $option->id ? 'true' : 'false' }}"
                                        >
                                            <span class="truncate">{{ $option->name }}</span>
                                            @if ($selectedCategoryId === $option->id)
                                                <svg class="w-4 h-4 shrink-0" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7"/></svg>
                                            @endif
                                        </button>
                                    </li>
                                @endforeach
                            @endforeach
                        </ul>
                    </fieldset>

                    @if ($brands->isNotEmpty())
                        <fieldset class="py-5">
                            <legend class="text-sm font-bold text-ink-950">Brand</legend>
                            <label for="filter-brand-search" class="sr-only">Find a brand</label>
                            <div class="relative mt-3">
                                <svg class="absolute left-3 top-1/2 -translate-y-1/2 w-4 h-4 text-ink-500 pointer-events-none" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M21 21l-4.35-4.35M17 10.5a6.5 6.5 0 11-13 0 6.5 6.5 0 0113 0z"/></svg>
                                <input id="filter-brand-search" type="search" x-model="brandQuery" placeholder="Find a brand" autocomplete="off" class="w-full h-11 pl-9 pr-3 text-sm rounded-md border"/>
                            </div>
                            <ul class="mt-2 max-h-48 overflow-y-auto -mx-1 px-1 space-y-0.5 text-sm">
                                @foreach ($brands as $b)
                                    <li x-show="!brandQuery || @js(mb_strtolower($b->name)).includes(brandQuery.toLowerCase().trim())">
                                        <button
                                            type="button"
                                            wire:click="selectBrand({{ $b->id }})"
                                            class="w-full flex items-center justify-between gap-2 min-h-10 px-3 rounded-md text-left transition-colors cursor-pointer {{ $selectedBrandId === $b->id ? 'bg-brand-50 text-brand-900 font-semibold' : 'text-ink-800 hover:bg-ink-50' }}"
                                            aria-pressed="{{ $selectedBrandId === $b->id ? 'true' : 'false' }}"
                                        >
                                            <span class="truncate">{{ $b->name }}</span>
                                            @if ($selectedBrandId === $b->id)
                                                <svg class="w-4 h-4 shrink-0" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7"/></svg>
                                            @endif
                                        </button>
                                    </li>
                                @endforeach
                            </ul>
                        </fieldset>
                    @endif

                    <fieldset class="py-5">
                        <legend class="text-sm font-bold text-ink-950">Price (৳)</legend>
                        <div class="mt-3 grid grid-cols-2 gap-3">
                            <div>
                                <label for="filter-min-price" class="block text-xs font-semibold text-ink-600 mb-1">Min</label>
                                <input id="filter-min-price" type="number" min="0" inputmode="numeric" placeholder="0" wire:model.blur="minPrice" class="w-full h-11 px-3 text-sm rounded-md border tabular-nums"/>
                            </div>
                            <div>
                                <label for="filter-max-price" class="block text-xs font-semibold text-ink-600 mb-1">Max</label>
                                <input id="filter-max-price" type="number" min="0" inputmode="numeric" placeholder="Any" wire:model.blur="maxPrice" class="w-full h-11 px-3 text-sm rounded-md border tabular-nums"/>
                            </div>
                        </div>
                    </fieldset>

                    <fieldset class="py-5">
                        <legend class="text-sm font-bold text-ink-950">Buying for</legend>
                        <div class="mt-3 grid grid-cols-3 border border-ink-300 rounded-md overflow-hidden text-[0.8125rem] font-semibold">
                            @foreach (['all' => 'Everything', 'retail' => 'Retail', 'wholesale' => 'Wholesale'] as $channelValue => $channelLabel)
                                <button
                                    type="button"
                                    wire:click="$set('channelFilter', '{{ $channelValue }}')"
                                    class="h-10 transition-colors cursor-pointer {{ ! $loop->last ? 'border-r border-ink-300' : '' }} {{ $channelFilter === $channelValue ? 'bg-brand-800 text-white' : 'bg-white text-ink-800 hover:bg-ink-50' }}"
                                    aria-pressed="{{ $channelFilter === $channelValue ? 'true' : 'false' }}"
                                >
                                    {{ $channelLabel }}
                                </button>
                            @endforeach
                        </div>
                    </fieldset>

                    <fieldset class="py-5">
                        <legend class="text-sm font-bold text-ink-950">Deals &amp; availability</legend>
                        <div class="mt-2">
                            @foreach ([
                                'onlyFlashSale' => 'Flash Sale Deals',
                                'inStockOnly' => 'In Stock Only',
                                'verifiedSupplierOnly' => 'Verified Suppliers Only',
                            ] as $toggleProperty => $toggleLabel)
                                <label class="flex items-center justify-between gap-3 min-h-11 cursor-pointer text-sm text-ink-800">
                                    <span>{{ $toggleLabel }}</span>
                                    <input type="checkbox" wire:model.live="{{ $toggleProperty }}" class="w-5 h-5 rounded border-ink-400 cursor-pointer"/>
                                </label>
                            @endforeach
                        </div>
                    </fieldset>
                </div>

                <div class="flex items-center gap-3 px-5 py-4 border-t border-ink-200 bg-white pb-[max(1rem,env(safe-area-inset-bottom))]">
                    <button type="button" wire:click="resetFilters" class="btn btn-quiet">
                        Clear all
                    </button>
                    <button type="button" @click="filtersOpen = false; $nextTick(() => document.getElementById('all-products')?.scrollIntoView({ behavior: 'smooth' }))" class="btn btn-primary flex-1">
                        Show {{ number_format($products->total()) }} {{ str('product')->plural($products->total()) }}
                    </button>
                </div>
            </div>
        </div>
    </section>

    <!-- ================= QUICK VIEW ================= -->
    @if ($showQuickView && $quickViewProduct)
        <div
            class="fixed inset-0 z-50 overflow-y-auto bg-ink-950/60 flex items-end sm:items-center justify-center sm:p-4"
            x-data
            x-trap.noscroll="true"
            @keydown.escape.window="$wire.closeQuickView()"
            role="dialog"
            aria-modal="true"
            aria-labelledby="quick-view-title"
        >
            <div
                class="bg-white w-full max-w-4xl rounded-t-xl sm:rounded-xl p-5 sm:p-8 shadow-2xl relative sm:my-8 max-h-[92dvh] overflow-y-auto"
                @click.outside="$wire.closeQuickView()"
            >
                <button
                    type="button"
                    wire:click="closeQuickView"
                    class="absolute top-3 right-3 grid place-items-center w-10 h-10 rounded-md text-ink-700 hover:text-ink-950 hover:bg-ink-100 transition z-10 cursor-pointer"
                    aria-label="Close"
                >
                    <svg class="w-5 h-5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12"/></svg>
                </button>

                <div class="grid grid-cols-1 md:grid-cols-2 gap-6 sm:gap-8 items-start">
                    <div class="space-y-3">
                        <div class="relative aspect-square bg-ink-50 rounded-lg overflow-hidden">
                            <img src="{{ $quickViewActiveImageUrl }}" alt="{{ $quickViewProduct->title }}" class="w-full h-full object-cover" />

                            @if ($quickViewProduct->discount_percentage)
                                <span class="absolute top-3 left-3 stamp stamp-deal">−{{ $quickViewProduct->discount_percentage }}% OFF</span>
                            @endif

                            @if ($quickViewProduct->seller?->sellerProfile?->is_on_vacation)
                                <div class="absolute bottom-3 inset-x-3 px-3 py-2 bg-amber-100 text-amber-950 text-[0.8125rem] font-bold text-center rounded-md ring-1 ring-amber-300">
                                    Seller Currently on Vacation
                                </div>
                            @endif
                        </div>

                        @if ($quickViewProduct->images->count() > 1)
                            <div class="flex gap-2 overflow-x-auto no-scrollbar p-1">
                                @foreach ($quickViewProduct->images as $img)
                                    <button
                                        type="button"
                                        wire:click="selectQuickViewImage('{{ $img->public_url }}')"
                                        class="shrink-0 w-16 h-16 rounded-md overflow-hidden transition cursor-pointer {{ $quickViewActiveImageUrl === $img->public_url ? 'ring-2 ring-ink-950 ring-offset-2' : 'ring-1 ring-ink-200 opacity-70 hover:opacity-100' }}"
                                        aria-label="Show photo {{ $loop->iteration }}"
                                        aria-pressed="{{ $quickViewActiveImageUrl === $img->public_url ? 'true' : 'false' }}"
                                    >
                                        <img src="{{ $img->public_url }}" alt="" class="w-full h-full object-cover"/>
                                    </button>
                                @endforeach
                            </div>
                        @endif
                    </div>

                    <div class="space-y-5">
                        <div>
                            <div class="flex flex-wrap items-center gap-x-3 gap-y-1 lot-line pr-10">
                                <span class="!text-brand-700">{{ $quickViewProduct->category?->name ?? 'Electronics' }}</span>
                                @if ($quickViewProduct->brand)
                                    <span>{{ $quickViewProduct->brand->name }}</span>
                                @endif
                                @if ($quickViewProduct->model_number)
                                    <span>Model {{ $quickViewProduct->model_number }}</span>
                                @endif
                            </div>

                            <h2 id="quick-view-title" class="mt-2 text-xl sm:text-2xl font-extrabold text-ink-950 leading-tight" style="font-stretch: 110%">
                                <a href="{{ route('catalog.show', $quickViewProduct->slug) }}" class="hover:underline decoration-ink-300">{{ $quickViewProduct->title }}</a>
                            </h2>

                            <div class="mt-2 flex flex-wrap items-center gap-2 text-[0.8125rem] text-ink-600">
                                <span>Sold by <strong class="text-ink-900 font-semibold">{{ $quickViewProduct->seller?->sellerProfile?->store_name ?? 'Factory Direct' }}</strong></span>
                                @if ($quickViewProduct->seller?->sellerProfile?->is_approved)
                                    <span class="seal">Verified</span>
                                @endif
                            </div>
                        </div>

                        <div class="py-4 border-y border-ink-200 flex items-end justify-between gap-4">
                            <div>
                                <span class="block text-xs font-semibold text-ink-600">Special Selling Price</span>
                                <div class="mt-1 flex flex-wrap items-baseline gap-x-2.5">
                                    <span class="denomination text-3xl text-ink-950">৳{{ number_format($quickViewProduct->effective_selling_price, 2) }}</span>
                                    @if ($quickViewProduct->regular_price && (float) $quickViewProduct->regular_price > $quickViewProduct->effective_selling_price)
                                        <span class="text-sm text-ink-500 line-through tabular-nums">৳{{ number_format((float) $quickViewProduct->regular_price, 2) }}</span>
                                    @endif
                                </div>
                            </div>

                            @if ($quickViewProduct->savings_amount > 0)
                                <span class="stamp bg-deal-50 text-deal-700 ring-1 ring-deal-200">Save ৳{{ number_format($quickViewProduct->savings_amount, 0) }}</span>
                            @endif
                        </div>

                        <ul class="space-y-1.5 text-[0.8125rem] text-ink-700">
                            @if ($quickViewProduct->warranty_period)
                                <li class="flex items-center gap-2"><x-storefront.icon name="shield" class="w-4 h-4 text-ink-500" />{{ $quickViewProduct->warranty_period }}</li>
                            @endif
                            <li class="flex items-center gap-2"><x-storefront.icon name="truck" class="w-4 h-4 text-ink-500" />{{ $quickViewProduct->delivery_info ?? '24-48 Hours Express Delivery' }}</li>
                        </ul>

                        @if ($quickViewProduct->variations->isNotEmpty())
                            <fieldset>
                                <legend class="text-sm font-bold text-ink-950">Select Variation</legend>
                                <div class="mt-2 flex flex-wrap gap-2">
                                    @foreach ($quickViewProduct->variations as $var)
                                        @php
                                            $attrSummary = $var->attributeValues->pluck('value')->implode(' / ') ?: $var->sku;
                                        @endphp
                                        <button
                                            type="button"
                                            wire:click="selectQuickViewVariation({{ $var->id }})"
                                            class="min-h-10 px-3 py-1.5 rounded-md text-[0.8125rem] cursor-pointer transition {{ $quickViewVariationId === $var->id ? 'ring-2 ring-ink-950 bg-white text-ink-950 font-bold' : 'ring-1 ring-ink-300 bg-white hover:ring-ink-700 text-ink-800' }}"
                                            aria-pressed="{{ $quickViewVariationId === $var->id ? 'true' : 'false' }}"
                                        >
                                            {{ $attrSummary }}
                                            <span class="ml-1 lot-line">{{ $var->stock_quantity }} left</span>
                                        </button>
                                    @endforeach
                                </div>
                            </fieldset>
                        @endif

                        <div class="flex flex-wrap items-center justify-between gap-3">
                            <div class="flex items-center gap-3">
                                <span class="text-sm font-bold text-ink-950" id="qv-qty-label">Quantity</span>
                                <div class="stepper" role="group" aria-labelledby="qv-qty-label">
                                    <button type="button" wire:click="updateQuickViewQuantity(-1)" aria-label="Decrease quantity" @disabled($quickViewQuantity <= 1)>
                                        <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" d="M5 12h14"/></svg>
                                    </button>
                                    <span aria-live="polite">{{ $quickViewQuantity }}</span>
                                    <button type="button" wire:click="updateQuickViewQuantity(1)" aria-label="Increase quantity">
                                        <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" d="M12 5v14M5 12h14"/></svg>
                                    </button>
                                </div>
                            </div>

                            <span class="inline-flex items-center gap-1.5 text-[0.8125rem] font-semibold text-emerald-800">
                                <span class="w-2 h-2 rounded-full bg-emerald-600" aria-hidden="true"></span>
                                In Stock Ready to Dispatch
                            </span>
                        </div>

                        <div class="grid grid-cols-2 gap-2.5 pt-1">
                            <button type="button" wire:click="quickViewAddToCart" wire:loading.attr="disabled" wire:target="quickViewAddToCart" class="btn btn-lg btn-outline">
                                Add to Cart
                            </button>
                            <button type="button" wire:click="quickViewBuyNow" wire:loading.attr="disabled" wire:target="quickViewBuyNow" class="btn btn-lg btn-primary">
                                Buy Now
                            </button>
                        </div>

                        <a href="{{ route('catalog.show', $quickViewProduct->slug) }}" class="text-link text-sm inline-block">
                            See full details and reviews
                        </a>
                    </div>
                </div>
            </div>
        </div>
    @endif
</div>

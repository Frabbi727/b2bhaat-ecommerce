<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" class="h-full bg-paper">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $title ?? 'B2B Haat - Premium E-Commerce & Wholesale Marketplace' }}</title>
    <meta name="description" content="{{ $metaDescription ?? 'Bangladesh\'s trusted multi-vendor marketplace for factory-direct electronics, smart TVs, home appliances, and wholesale sourcing with verified escrow protection.' }}">
    <link rel="canonical" href="{{ url()->current() }}">
    <x-brand.favicons />
    <meta name="theme-color" content="#123f33">

    <!-- Open Graph / Social SEO -->
    <meta property="og:type" content="website">
    <meta property="og:url" content="{{ url()->current() }}">
    <meta property="og:title" content="{{ $title ?? 'B2B Haat - Premium E-Commerce & Wholesale Marketplace' }}">
    <meta property="og:description" content="{{ $metaDescription ?? 'Shop authentic electronics, smart TVs, appliances, and factory-direct inventory with nationwide delivery.' }}">
    <meta property="og:image" content="{{ $metaImage ?? asset('images/brand/og-image.png') }}">

    <!-- Twitter Cards -->
    <meta name="twitter:card" content="summary_large_image">
    <meta name="twitter:title" content="{{ $title ?? 'B2B Haat - Premium E-Commerce & Wholesale Marketplace' }}">
    <meta name="twitter:description" content="{{ $metaDescription ?? 'Shop authentic electronics, smart TVs, appliances, and factory-direct inventory with nationwide delivery.' }}">
    <meta name="twitter:image" content="{{ $metaImage ?? asset('images/brand/og-image.png') }}">

    @stack('jsonld')
    <link rel="preload" href="{{ asset('fonts/archivo/archivo-var-latin.woff2') }}" as="font" type="font/woff2" crossorigin>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    @livewireStyles
</head>
<body class="flex flex-col min-h-screen bg-paper text-ink-900 antialiased font-sans" style="scrollbar-gutter: stable;">
    <a href="#main" class="sr-only focus:not-sr-only focus:fixed focus:top-2 focus:left-2 focus:z-[70] focus:px-4 focus:py-2 focus:rounded-md focus:bg-white focus:text-ink-950 focus:font-bold">Skip to content</a>

    @php
        $topStrip = \App\Models\Banner::active()->forPosition('top_strip')->first();
        $storeConfig = app(\App\Services\Settings\StoreConfigurationService::class);
        $identity = $storeConfig->getStoreIdentity();
        $helpline = $identity['helpline'];
        $buyerPaymentMethods = \App\Models\PaymentMethod::availableToBuyers()->where('slug', '!=', \App\Models\PaymentMethod::MOCK)->get();
        $returnWindowHours = $storeConfig->getEscrowHoldingPeriodHours();
        $hasLiveMixMatch = \App\Models\MixMatchOffer::query()->live()->get()->contains(fn (\App\Models\MixMatchOffer $offer): bool => $offer->eligibleProductQuery()->listable()->exists());
        $activeCategoryParam = (int) request()->query('category');
    @endphp

    <!-- Utility strip: announcement, helpline, tracking and sign-in -->
    <div class="bg-ink-950 text-ink-300 text-xs">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 min-h-9 py-1.5 flex flex-wrap items-center justify-between gap-x-6 gap-y-1">
            <div class="min-w-0">
                @if ($topStrip)
                    <a href="{{ $topStrip->link_url }}" class="inline-flex items-center gap-2 text-white hover:underline">
                        <span class="w-1.5 h-1.5 rounded-full bg-thread shrink-0" aria-hidden="true"></span>
                        <span class="font-semibold">{{ $topStrip->title }}</span>
                        @if ($topStrip->subtitle)
                            <span class="hidden md:inline text-ink-400">{{ $topStrip->subtitle }}</span>
                        @endif
                    </a>
                @else
                    <span class="text-ink-300">{{ $identity['announcement'] }}</span>
                @endif
            </div>

            <div class="flex items-center gap-4">
                @if ($helpline)
                    <a href="tel:{{ preg_replace('/[^0-9+]/', '', $helpline) }}" class="hidden md:inline hover:text-white">Helpline <strong class="font-semibold text-white tabular-nums">{{ $helpline }}</strong></a>
                @endif
                <a href="{{ route('tracking.index') }}" class="hover:text-white">Track order</a>
                @auth
                    <form action="{{ route('logout') }}" method="POST" class="inline">
                        @csrf
                        <button type="submit" class="hover:text-white cursor-pointer">Logout</button>
                    </form>
                @else
                    <span class="flex items-center gap-3">
                        <a href="{{ route('login') }}" class="font-semibold text-white hover:underline">Sign In</a>
                        <a href="{{ route('register') }}" class="hover:text-white">Register</a>
                    </span>
                    @if (app()->environment('local', 'testing'))
                        <span class="hidden xl:flex items-center gap-1 text-xs">
                            <span class="text-ink-400">Demo</span>
                            <a href="{{ route('demo.login', 'retail') }}" class="px-1.5 py-0.5 rounded-sm ring-1 ring-ink-700 hover:ring-ink-400 hover:text-white">Buyer</a>
                            <a href="{{ route('demo.login', 'wholesale') }}" class="px-1.5 py-0.5 rounded-sm ring-1 ring-ink-700 hover:ring-ink-400 hover:text-white">Wholesale</a>
                            <a href="{{ route('demo.login', 'seller') }}" class="px-1.5 py-0.5 rounded-sm ring-1 ring-ink-700 hover:ring-ink-400 hover:text-white">Seller</a>
                            <a href="{{ route('demo.login', 'admin') }}" class="px-1.5 py-0.5 rounded-sm ring-1 ring-ink-700 hover:ring-ink-400 hover:text-white">Admin</a>
                        </span>
                    @endif
                @endauth
            </div>
        </div>
    </div>

    @php
        $wishlistCount = auth()->check() ? auth()->user()->wishlists()->whereHas('product', fn ($query) => $query->sellable())->count() : 0;

        $navCategories = \App\Models\Category::where('is_active', true)
            ->whereNull('parent_id')
            ->with(['children' => fn ($children) => $children->where('is_active', true)->orderBy('sort_order')])
            ->orderBy('sort_order')
            ->get();

        $navCategoryOptions = $navCategories->flatMap(fn ($parent) => collect([[
            'id' => $parent->id,
            'name' => $parent->name,
            'parent' => null,
            'url' => route('catalog.index', ['category' => $parent->id]),
        ]])->concat($parent->children->map(fn ($child) => [
            'id' => $child->id,
            'name' => $child->name,
            'parent' => $parent->name,
            'url' => route('catalog.index', ['category' => $child->id]),
        ])))->values();
    @endphp

    <!-- Main header: logo, search (the primary action), saved items, cart and account -->
    <header class="sticky top-0 z-40 bg-white border-b border-ink-200">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 py-3 grid grid-cols-[auto_1fr_auto] lg:grid-cols-[15rem_1fr_auto] items-center gap-x-3 sm:gap-x-6 gap-y-3">
            <a href="{{ route('catalog.index') }}" class="flex items-center gap-2.5 shrink-0 rounded-md" aria-label="{{ $identity['name'] }} home">
                <x-brand.logo alt="" width="40" height="40" class="w-9 h-9 sm:w-10 sm:h-10 object-contain shrink-0" />
                <span class="hidden sm:block leading-none">
                    <span class="block text-[1.3125rem] font-extrabold tracking-[-0.03em] text-ink-950" style="font-stretch: 125%">{{ $identity['name'] }}</span>
                    <span class="hidden lg:block mt-1 text-[0.6875rem] font-semibold text-ink-500" style="font-stretch: 85%">Factory direct. Payment held until delivery.</span>
                </span>
            </a>

            <!-- Search: own full-width row on phones -->
            <div class="col-span-3 row-start-2 sm:col-span-1 sm:row-start-1 sm:col-start-2 w-full max-w-3xl justify-self-center">
                <livewire:storefront.header-search />
            </div>

            <div class="col-start-3 row-start-1 flex items-center justify-end gap-1">
                <a
                    href="{{ route('customer.wishlist') }}"
                    class="relative grid place-items-center w-11 h-11 rounded-lg text-ink-900 hover:bg-ink-100 transition"
                    aria-label="Saved items{{ $wishlistCount > 0 ? ', '.$wishlistCount : '' }}"
                >
                    <svg class="w-6 h-6" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M12 20.25s-7.5-4.6-7.5-10.1A4.15 4.15 0 0112 7.6a4.15 4.15 0 017.5 2.55c0 5.5-7.5 10.1-7.5 10.1z"/></svg>
                    @if ($wishlistCount > 0)
                        <span class="absolute top-0.5 right-0.5 grid place-items-center min-w-[1.125rem] h-[1.125rem] px-1 rounded-full bg-deal-600 text-white text-[10px] font-extrabold tabular-nums ring-2 ring-white">{{ $wishlistCount }}</span>
                    @endif
                </a>

                <livewire:storefront.cart-badge />

                @auth
                    <div class="relative" x-data="{ open: false }" @keydown.escape="open = false; $refs.accountTrigger.focus()">
                        <button
                            x-ref="accountTrigger"
                            @click="open = !open"
                            type="button"
                            :aria-expanded="open"
                            aria-haspopup="menu"
                            class="flex items-center gap-2 h-11 pl-1.5 pr-2 rounded-lg hover:bg-ink-100 transition cursor-pointer"
                        >
                            <span class="grid place-items-center w-8 h-8 rounded-full bg-brand-800 text-white text-sm font-extrabold uppercase" aria-hidden="true">{{ mb_substr(auth()->user()->name, 0, 1) }}</span>
                            <span class="hidden lg:block max-w-[7rem] truncate text-[0.8125rem] font-semibold text-ink-900">{{ auth()->user()->name }}</span>
                            <svg class="hidden sm:block w-4 h-4 text-ink-500 transition-transform duration-200" :class="open && 'rotate-180'" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M19 9l-7 7-7-7"/></svg>
                        </button>
                        <div
                            x-show="open"
                            @click.outside="open = false"
                            x-cloak
                            x-transition:enter="transition ease-out duration-150"
                            x-transition:enter-start="opacity-0 -translate-y-1"
                            x-transition:enter-end="opacity-100 translate-y-0"
                            x-transition:leave="transition ease-in duration-100"
                            x-transition:leave-start="opacity-100"
                            x-transition:leave-end="opacity-0"
                            class="menu-sheet absolute right-0 mt-2 w-64 py-1.5 z-50 text-sm"
                            role="menu"
                        >
                            <div class="px-4 py-2.5 border-b border-ink-100">
                                <div class="text-xs text-ink-500">Signed in as</div>
                                <div class="font-semibold text-ink-950 truncate">{{ auth()->user()->email ?? auth()->user()->name }}</div>
                            </div>
                            <div class="py-1">
                                <a href="{{ route('customer.orders') }}" role="menuitem" class="flex items-center h-10 px-4 text-ink-800 hover:bg-ink-50 hover:text-ink-950 {{ request()->routeIs('customer.orders') ? 'font-bold text-brand-800' : '' }}">My orders and receipts</a>
                                <a href="{{ route('customer.rfqs') }}" role="menuitem" class="flex items-center h-10 px-4 text-ink-800 hover:bg-ink-50 hover:text-ink-950 {{ request()->routeIs('customer.rfqs') ? 'font-bold text-brand-800' : '' }}">My quotations</a>
                                <a href="{{ route('customer.addresses') }}" role="menuitem" class="flex items-center h-10 px-4 text-ink-800 hover:bg-ink-50 hover:text-ink-950 {{ request()->routeIs('customer.addresses') ? 'font-bold text-brand-800' : '' }}">Delivery addresses</a>
                                <a href="{{ route('customer.wishlist') }}" role="menuitem" class="flex items-center h-10 px-4 text-ink-800 hover:bg-ink-50 hover:text-ink-950 {{ request()->routeIs('customer.wishlist') ? 'font-bold text-brand-800' : '' }}">Saved items</a>
                            </div>
                            <div class="pt-1 border-t border-ink-100">
                                <form action="{{ route('logout') }}" method="POST">
                                    @csrf
                                    <button type="submit" role="menuitem" class="w-full flex items-center h-10 px-4 text-left text-ink-800 hover:bg-ink-50 hover:text-rose-700 cursor-pointer">Sign Out</button>
                                </form>
                            </div>
                        </div>
                    </div>
                @endauth
            </div>
        </div>

        <!-- Ruled border of cells: the category picker stays outside the scrolling strip so its panel is never clipped -->
        <div class="border-t border-ink-200">
            <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 flex items-stretch">
                <div
                    class="relative shrink-0"
                    x-data="{
                        open: false,
                        query: '',
                        active: 0,
                        options: @js($navCategoryOptions),
                        get matches() {
                            const needle = this.query.toLowerCase().trim();
                            if (! needle) { return this.options; }
                            return this.options.filter((option) => option.name.toLowerCase().includes(needle));
                        },
                        toggle() {
                            this.open = ! this.open;
                            if (this.open) {
                                this.query = '';
                                this.active = 0;
                                this.$nextTick(() => this.$refs.categoryInput.focus());
                            }
                        },
                        close() {
                            this.open = false;
                            this.$refs.categoryTrigger.focus();
                        },
                        move(step) {
                            const count = this.matches.length;
                            if (! count) { return; }
                            this.active = (this.active + step + count) % count;
                            this.$nextTick(() => this.$refs.categoryList.querySelector('[aria-selected=true]')?.scrollIntoView({ block: 'nearest' }));
                        },
                        go(option) {
                            if (option) { window.location.href = option.url; }
                        },
                    }"
                    @keydown.escape="if (open) { close() }"
                    @click.outside="open = false"
                >
                    <button
                        x-ref="categoryTrigger"
                        type="button"
                        @click="toggle()"
                        :aria-expanded="open"
                        aria-haspopup="listbox"
                        class="cell border-l border-ink-200 cursor-pointer !font-bold text-ink-950"
                        :class="open && 'is-active'"
                    >
                        <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M4 6h16M4 12h16M4 18h10"/></svg>
                        <span>All Categories</span>
                        <svg class="w-3.5 h-3.5 transition-transform duration-200" :class="open && 'rotate-180'" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M19 9l-7 7-7-7"/></svg>
                    </button>

                    <div
                        x-show="open"
                        x-cloak
                        x-transition:enter="transition ease-out duration-150"
                        x-transition:enter-start="opacity-0 -translate-y-1"
                        x-transition:enter-end="opacity-100 translate-y-0"
                        x-transition:leave="transition ease-in duration-100"
                        x-transition:leave-start="opacity-100"
                        x-transition:leave-end="opacity-0"
                        class="menu-sheet absolute left-0 top-full mt-1 w-[min(24rem,calc(100vw-2rem))] z-50 overflow-hidden"
                    >
                        <div class="p-2 border-b border-ink-100">
                            <label for="nav-category-search" class="sr-only">Search categories</label>
                            <div class="relative">
                                <svg class="absolute left-3 top-1/2 -translate-y-1/2 w-4 h-4 text-ink-500 pointer-events-none" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M21 21l-4.35-4.35M17 10.5a6.5 6.5 0 11-13 0 6.5 6.5 0 0113 0z"/></svg>
                                <input
                                    id="nav-category-search"
                                    x-ref="categoryInput"
                                    x-model="query"
                                    @input="active = 0"
                                    @keydown.arrow-down.prevent="move(1)"
                                    @keydown.arrow-up.prevent="move(-1)"
                                    @keydown.enter.prevent="go(matches[active])"
                                    type="text"
                                    role="combobox"
                                    aria-autocomplete="list"
                                    aria-controls="nav-category-list"
                                    :aria-activedescendant="matches[active] ? 'nav-category-' + matches[active].id : null"
                                    placeholder="Type a category name"
                                    autocomplete="off"
                                    class="w-full h-11 pl-9 pr-3 text-sm rounded-md border bg-ink-50 focus:bg-white"
                                />
                            </div>
                        </div>

                        <ul id="nav-category-list" x-ref="categoryList" role="listbox" aria-label="Categories" class="max-h-[min(22rem,60dvh)] overflow-y-auto overscroll-contain p-1.5">
                            <template x-for="(option, index) in matches" :key="option.id">
                                <li role="option" :id="'nav-category-' + option.id" :aria-selected="index === active">
                                    <a
                                        :href="option.url"
                                        @mouseenter="active = index"
                                        tabindex="-1"
                                        class="flex items-center justify-between gap-3 min-h-10 py-2 pr-3 rounded-md text-sm transition-colors"
                                        :class="[
                                            index === active ? 'bg-brand-50 text-brand-900' : 'text-ink-700',
                                            option.parent ? 'pl-7' : 'pl-3 font-semibold text-ink-950',
                                        ]"
                                    >
                                        <span class="truncate" x-text="option.name"></span>
                                        <span x-show="option.parent && query" x-text="option.parent" class="shrink-0 text-xs text-ink-500"></span>
                                    </a>
                                </li>
                            </template>
                            <li x-show="! matches.length" class="px-3 py-8 text-center text-sm text-ink-600">
                                No category matches &ldquo;<span x-text="query"></span>&rdquo;
                            </li>
                        </ul>

                        <a href="{{ route('catalog.index') }}#all-products" class="flex items-center justify-between h-12 px-4 border-t border-ink-100 text-sm font-bold text-brand-800 hover:bg-ink-50">
                            Browse all products
                            <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M9 5l7 7-7 7"/></svg>
                        </a>
                    </div>
                </div>

                <nav aria-label="Shop" class="cell-strip flex-1 !border-l-0">
                    @foreach ($navCategories->take(6) as $navCategory)
                        <a
                            href="{{ route('catalog.index', ['category' => $navCategory->id]) }}"
                            class="cell !hidden lg:!inline-flex"
                            @if ($activeCategoryParam === $navCategory->id) aria-current="page" @endif
                        >{{ $navCategory->name }}</a>
                    @endforeach
                    <span class="flex-1 min-w-4 border-r border-ink-200" aria-hidden="true"></span>
                    <a href="{{ route('flash-sales.index') }}" class="cell {{ request()->routeIs('flash-sales.*') ? '!bg-deal-800 !text-white' : '!text-deal-700 hover:!bg-deal-50' }}" @if (request()->routeIs('flash-sales.*')) aria-current="page" @endif>
                        <svg class="w-3.5 h-3.5" fill="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path d="M13 2L4.5 13.5H11L10 22l8.5-11.5H12L13 2z"/></svg>
                        Flash Deals
                    </a>
                    @if ($hasLiveMixMatch)
                        <a href="{{ route('mix-match.index') }}" class="cell" @if (request()->routeIs('mix-match.*')) aria-current="page" @endif>Mix &amp; Match</a>
                    @endif
                    <a href="{{ route('wholesale.upgrade') }}" class="cell" @if (request()->routeIs('wholesale.upgrade')) aria-current="page" @endif>Wholesale Prices</a>
                    <a href="{{ route('seller.register') }}" class="cell" @if (request()->routeIs('seller.register')) aria-current="page" @endif>Sell on {{ $identity['name'] }}</a>
                </nav>
            </div>
        </div>
    </header>

    <!-- Global Flash Alerts -->
    @if (session('success') || session('status'))
        <div class="max-w-7xl w-full mx-auto px-4 sm:px-6 lg:px-8 pt-4">
            <div class="flex items-center gap-3 px-4 py-3 rounded-lg bg-brand-50 ring-1 ring-brand-200 text-brand-900 text-sm font-semibold" role="status">
                <svg class="w-5 h-5 text-brand-700 shrink-0" fill="none" stroke="currentColor" stroke-width="2.2" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7"/></svg>
                <span>{{ session('success') ?? session('status') }}</span>
            </div>
        </div>
    @endif

    @if (session('error'))
        <div class="max-w-7xl w-full mx-auto px-4 sm:px-6 lg:px-8 pt-4">
            <div class="flex items-center gap-3 px-4 py-3 rounded-lg bg-rose-50 ring-1 ring-rose-200 text-rose-900 text-sm font-semibold" role="alert">
                <svg class="w-5 h-5 text-rose-700 shrink-0" fill="none" stroke="currentColor" stroke-width="2.2" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M12 8v4m0 4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
                <span>{{ session('error') }}</span>
            </div>
        </div>
    @endif

    <main id="main" class="flex-1 pb-20 md:pb-0">
        {{ $slot }}
    </main>

    <!-- Footer: the intaglio field closes every page -->
    <footer class="relative mt-20 bg-brand-900 text-brand-100 text-sm pb-20 md:pb-0 overflow-hidden">
        <div class="guilloche-band absolute inset-x-0 top-0 h-12 text-brand-700" aria-hidden="true"></div>

        <div class="relative max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 pt-16">
            <!-- The four promises, set as ruled columns -->
            <dl class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 border-y border-brand-700">
                <div class="py-5 sm:pr-6 border-b sm:border-r lg:border-b-0 border-brand-700">
                    <dt class="text-white font-bold" style="font-stretch: 112%">Verified sellers</dt>
                    <dd class="mt-1 text-brand-200 text-[0.8125rem]">Every seller's trade licence is checked before they can sell.</dd>
                </div>
                <div class="py-5 sm:pl-6 lg:pr-6 border-b lg:border-b-0 lg:border-r border-brand-700">
                    <dt class="text-white font-bold" style="font-stretch: 112%">Returns within {{ $returnWindowHours }} {{ str('hour')->plural($returnWindowHours) }}</dt>
                    <dd class="mt-1 text-brand-200 text-[0.8125rem]">Your payment is held until then. <a href="{{ route('pages.returns') }}" class="underline hover:text-white">Read the return policy</a></dd>
                </div>
                <div class="py-5 sm:pr-6 lg:px-6 border-b sm:border-b-0 sm:border-r border-brand-700">
                    <dt class="text-white font-bold" style="font-stretch: 112%">Pay your way</dt>
                    <dd class="mt-1 text-brand-200 text-[0.8125rem]">{{ $buyerPaymentMethods->pluck('name')->implode(', ') ?: 'Cash on delivery' }}</dd>
                </div>
                <div class="py-5 sm:pl-6">
                    <dt class="text-white font-bold" style="font-stretch: 112%">Delivery all over Bangladesh</dt>
                    <dd class="mt-1 text-brand-200 text-[0.8125rem]">Inside Dhaka in {{ $storeConfig->getDeliverySla('inside_dhaka') }}</dd>
                </div>
            </dl>

            <div class="py-12 grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-12 gap-x-6 gap-y-10">
                <div class="col-span-2 sm:col-span-3 lg:col-span-5 space-y-5 lg:pr-10">
                    <div class="flex items-center gap-3">
                        <span class="grid place-items-center w-11 h-11 rounded-md bg-white p-1"><x-brand.logo alt="" width="36" height="36" class="w-9 h-9 object-contain" /></span>
                        <span class="text-white text-xl font-extrabold tracking-[-0.03em]" style="font-stretch: 125%">{{ $identity['name'] }}</span>
                    </div>
                    <p class="max-w-sm leading-relaxed text-brand-200">
                        Buy straight from verified factories and importers in Bangladesh: one piece at the shop price, or in bulk at wholesale prices.
                    </p>
                    <div class="space-y-1 text-brand-200">
                        @if ($identity['helpline'])
                            <div>Customer service <a href="tel:{{ preg_replace('/[^0-9+]/', '', $identity['helpline']) }}" class="font-semibold text-white hover:underline tabular-nums">{{ $identity['helpline'] }}</a></div>
                        @endif
                        @if ($identity['email'])
                            <div>Email <a href="mailto:{{ $identity['email'] }}" class="font-semibold text-white hover:underline">{{ $identity['email'] }}</a></div>
                        @endif
                        @if ($identity['address'])
                            <div>{{ $identity['address'] }}</div>
                        @endif
                    </div>
                    @if ($identity['social'] !== [])
                        <div class="flex items-center gap-2 flex-wrap">
                            @foreach ($identity['social'] as $network => $socialUrl)
                                <a href="{{ $socialUrl }}" target="_blank" rel="noopener noreferrer" class="inline-flex items-center h-9 px-3 rounded-md ring-1 ring-brand-600 text-xs font-semibold text-white hover:bg-brand-800 transition">{{ \App\Services\Settings\StoreConfigurationService::SOCIAL_NETWORKS[$network] }}</a>
                            @endforeach
                        </div>
                    @endif
                    @if ($buyerPaymentMethods->isNotEmpty())
                        <div>
                            <div class="text-xs text-brand-300 mb-2">We accept</div>
                            <div class="flex items-center gap-2 flex-wrap">
                                @foreach ($buyerPaymentMethods as $buyerPaymentMethod)
                                    <span class="inline-flex items-center h-8 px-3 rounded-md bg-white text-ink-950 text-xs font-bold">{{ $buyerPaymentMethod->name }}</span>
                                @endforeach
                            </div>
                        </div>
                    @endif
                </div>

                <div class="lg:col-span-2">
                    <h2 class="text-white font-bold mb-4" style="font-stretch: 112%">Shop</h2>
                    <ul class="space-y-2.5">
                        @foreach ($navCategories->take(5) as $fc)
                            <li><a href="{{ route('catalog.index', ['category' => $fc->id]) }}" class="hover:text-white hover:underline">{{ $fc->name }}</a></li>
                        @endforeach
                        <li><a href="{{ route('flash-sales.index') }}" class="hover:text-white hover:underline">Flash Deals</a></li>
                        <li><a href="{{ route('mix-match.index') }}" class="hover:text-white hover:underline">Mix &amp; Match</a></li>
                        <li><a href="{{ route('catalog.index') }}#all-products" class="font-semibold text-white hover:underline">All products</a></li>
                    </ul>
                </div>

                <div class="lg:col-span-2">
                    <h2 class="text-white font-bold mb-4" style="font-stretch: 112%">Help</h2>
                    <ul class="space-y-2.5">
                        <li><a href="{{ route('tracking.index') }}" class="hover:text-white hover:underline">Track your order</a></li>
                        <li><a href="{{ route('customer.orders') }}" class="hover:text-white hover:underline">Orders and invoices</a></li>
                        <li><a href="{{ route('customer.wishlist') }}" class="hover:text-white hover:underline">Saved items</a></li>
                        <li><a href="{{ route('pages.returns') }}" class="hover:text-white hover:underline">Returns and refunds</a></li>
                        <li><a href="{{ route('pages.contact') }}" class="hover:text-white hover:underline">Contact us</a></li>
                    </ul>
                </div>

                <div class="lg:col-span-3">
                    <h2 class="text-white font-bold mb-4" style="font-stretch: 112%">For business</h2>
                    <ul class="space-y-2.5">
                        <li><a href="{{ route('wholesale.upgrade') }}" class="hover:text-white hover:underline">Get wholesale prices</a></li>
                        <li><a href="{{ route('seller.register') }}" class="hover:text-white hover:underline">Sell on {{ $identity['name'] }}</a></li>
                    </ul>
                    <h2 class="text-white font-bold mt-8 mb-4" style="font-stretch: 112%">Company</h2>
                    <ul class="space-y-2.5">
                        <li><a href="{{ route('pages.about') }}" class="hover:text-white hover:underline">About us</a></li>
                        <li><a href="{{ route('pages.terms') }}" class="hover:text-white hover:underline">Terms and conditions</a></li>
                        <li><a href="{{ route('pages.privacy') }}" class="hover:text-white hover:underline">Privacy policy</a></li>
                    </ul>
                </div>
            </div>

            <div class="py-5 border-t border-brand-700 text-xs text-brand-300">
                &copy; {{ date('Y') }} {{ $identity['name'] }}. All rights reserved.
            </div>
        </div>
    </footer>

    <!-- Mobile App Bottom Navigation Bar (phones) -->
    @php
        $cartCount = app(\App\Services\Cart\CartSessionService::class)->getItemCount();
        $tabClass = 'relative flex flex-col items-center justify-center gap-1 h-14 text-[11px] font-semibold transition-colors';
        $tabIsHome = request()->routeIs('catalog.index') && ! request()->hasAny(['search', 'category']);
        $tabIsDeals = request()->routeIs('flash-sales.*');
        $tabIsCart = request()->routeIs('cart.index');
        $tabIsTrack = request()->routeIs('tracking.*', 'order.track.token');
        $tabIsAccount = request()->routeIs('customer.*', 'login', 'register');
    @endphp
    <nav class="md:hidden fixed bottom-0 inset-x-0 z-40 grid grid-cols-5 bg-white border-t border-ink-200 pb-[env(safe-area-inset-bottom)]" aria-label="Main">
        <a href="{{ route('catalog.index') }}" class="{{ $tabClass }} {{ $tabIsHome ? 'text-brand-800' : 'text-ink-600' }}" @if ($tabIsHome) aria-current="page" @endif>
            @if ($tabIsHome)<span class="absolute top-0 inset-x-5 h-0.5 bg-brand-800" aria-hidden="true"></span>@endif
            <svg class="w-6 h-6" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M4 10.5L12 4l8 6.5V20a1 1 0 01-1 1h-4.5v-6h-5v6H5a1 1 0 01-1-1v-9.5z"/></svg>
            <span>Home</span>
        </a>
        <a href="{{ route('flash-sales.index') }}" class="{{ $tabClass }} {{ $tabIsDeals ? 'text-deal-700' : 'text-ink-600' }}" @if ($tabIsDeals) aria-current="page" @endif>
            @if ($tabIsDeals)<span class="absolute top-0 inset-x-5 h-0.5 bg-deal-600" aria-hidden="true"></span>@endif
            <svg class="w-6 h-6" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M13 3L5 13.5h6L10 21l8-10.5h-6L13 3z"/></svg>
            <span>Deals</span>
        </a>
        <a href="{{ route('cart.index') }}" class="{{ $tabClass }} {{ $tabIsCart ? 'text-brand-800' : 'text-ink-600' }}" @if ($tabIsCart) aria-current="page" @endif>
            @if ($tabIsCart)<span class="absolute top-0 inset-x-5 h-0.5 bg-brand-800" aria-hidden="true"></span>@endif
            <span class="relative">
                <svg class="w-6 h-6" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M3 4h2l2.2 10.2a1 1 0 001 .8h9.4a1 1 0 001-.76L20.5 8H6.2"/><circle cx="9" cy="19.5" r="1.4"/><circle cx="17" cy="19.5" r="1.4"/></svg>
                @if ($cartCount > 0)
                    <span class="absolute -top-1.5 -right-2.5 grid place-items-center min-w-[1.125rem] h-[1.125rem] px-1 rounded-full bg-brand-800 text-white text-[10px] font-extrabold tabular-nums ring-2 ring-white">{{ $cartCount }}</span>
                @endif
            </span>
            <span>Cart</span>
        </a>
        <a href="{{ route('tracking.index') }}" class="{{ $tabClass }} {{ $tabIsTrack ? 'text-brand-800' : 'text-ink-600' }}" @if ($tabIsTrack) aria-current="page" @endif>
            @if ($tabIsTrack)<span class="absolute top-0 inset-x-5 h-0.5 bg-brand-800" aria-hidden="true"></span>@endif
            <svg class="w-6 h-6" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M3 7h11v9H3zM14 10h4l3 3v3h-7"/><circle cx="7" cy="17.5" r="1.6"/><circle cx="17" cy="17.5" r="1.6"/></svg>
            <span>Track</span>
        </a>
        <a href="{{ auth()->check() ? route('customer.orders') : route('login') }}" class="{{ $tabClass }} {{ $tabIsAccount ? 'text-brand-800' : 'text-ink-600' }}" @if ($tabIsAccount) aria-current="page" @endif>
            @if ($tabIsAccount)<span class="absolute top-0 inset-x-5 h-0.5 bg-brand-800" aria-hidden="true"></span>@endif
            <svg class="w-6 h-6" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="8" r="3.6"/><path stroke-linecap="round" d="M5 20.5c.9-3.6 3.6-5.5 7-5.5s6.1 1.9 7 5.5"/></svg>
            <span>{{ auth()->check() ? 'Account' : 'Login' }}</span>
        </a>
    </nav>

    <!-- Toasts: pages dispatch a "toast" event (message, tone, cart) instead of showing a banner at the top of the page -->
    <div
        x-data="{
            toasts: [],
            add(detail) {
                const id = Date.now() + Math.random();
                this.toasts.push({ id, message: detail.message, tone: detail.tone ?? 'success', cart: detail.cart ?? false });
                if (this.toasts.length > 3) { this.toasts.shift(); }
                setTimeout(() => this.remove(id), detail.tone === 'error' ? 7000 : 4500);
            },
            remove(id) {
                this.toasts = this.toasts.filter((toast) => toast.id !== id);
            },
        }"
        @toast.window="add($event.detail)"
        role="status"
        aria-live="polite"
        class="fixed z-[60] inset-x-3 bottom-[5.5rem] md:bottom-6 md:left-auto md:right-6 md:w-[24rem] flex flex-col gap-2 pointer-events-none"
    >
        <template x-for="toast in toasts" :key="toast.id">
            <div
                x-transition:enter="transition ease-out duration-300"
                x-transition:enter-start="opacity-0 translate-y-3 scale-[0.98]"
                x-transition:enter-end="opacity-100 translate-y-0 scale-100"
                x-transition:leave="transition ease-in duration-150"
                x-transition:leave-start="opacity-100"
                x-transition:leave-end="opacity-0 translate-y-1"
                class="pointer-events-auto flex items-start gap-3 p-3 pr-2 rounded-lg bg-ink-950 text-white shadow-[0_12px_32px_-8px_rgb(15_23_20/0.45)]"
            >
                <span class="grid place-items-center w-7 h-7 rounded-full shrink-0" :class="toast.tone === 'error' ? 'bg-rose-500/25 text-rose-200' : 'bg-brand-500/30 text-brand-100'">
                    <svg x-show="toast.tone !== 'error'" class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7"/></svg>
                    <svg x-show="toast.tone === 'error'" class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M12 8v4m0 4h.01"/></svg>
                </span>
                <p class="flex-1 pt-1 text-sm leading-snug" x-text="toast.message"></p>
                <a x-show="toast.cart" href="{{ route('cart.index') }}" class="shrink-0 self-center h-9 px-3 inline-flex items-center rounded-md bg-white text-ink-950 text-[0.8125rem] font-bold hover:bg-brand-100">View cart</a>
                <button type="button" @click="remove(toast.id)" class="shrink-0 grid place-items-center w-9 h-9 rounded-md text-ink-400 hover:text-white hover:bg-white/10 cursor-pointer" aria-label="Dismiss">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12"/></svg>
                </button>
            </div>
        </template>
    </div>

    @livewireScripts
</body>
</html>

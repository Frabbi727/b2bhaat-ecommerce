<div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 py-8 space-y-8">
    <!-- Breadcrumb -->
    <nav class="flex items-center gap-2 text-xs text-ink-500">
        <a href="{{ route('catalog.index') }}" class="hover:underline">Shop</a>
        <span>/</span>
        <span class="text-ink-400">Sellers</span>
        <span>/</span>
        <span class="text-ink-800 font-semibold">{{ $sellerProfile->store_name }}</span>
    </nav>

    <!-- Factory Profile Header Card -->
    <div class="rounded-lg bg-brand-800 text-white p-6 sm:p-10 relative overflow-hidden">
        <div class="guilloche absolute -right-40 -top-48 w-[36rem] h-[36rem] text-brand-600/55 animate-draw pointer-events-none" aria-hidden="true"></div>
        <div class="relative z-10 flex flex-col md:flex-row md:items-center justify-between gap-6">
            <div class="space-y-3 max-w-2xl">
                <div class="flex flex-wrap items-center gap-x-3 gap-y-2">
                    <h1 class="display text-[clamp(1.875rem,1.3rem+2.4vw,3rem)] text-white">
                        {{ $sellerProfile->store_name }}
                    </h1>
                    <span class="seal">
                        <svg class="w-3.5 h-3.5" fill="currentColor" viewBox="0 0 20 20"><path fill-rule="evenodd" d="M6.267 3.455a3.066 3.066 0 001.745-.723 3.066 3.066 0 013.976 0 3.066 3.066 0 001.745.723 3.066 3.066 0 012.812 2.812c.051.643.304 1.254.723 1.745a3.066 3.066 0 010 3.976 3.066 3.066 0 00-.723 1.745 3.066 3.066 0 01-2.812 2.812 3.066 3.066 0 00-1.745.723 3.066 3.066 0 01-3.976 0 3.066 3.066 0 00-1.745-.723 3.066 3.066 0 01-2.812-2.812 3.066 3.066 0 00-.723-1.745 3.066 3.066 0 010-3.976 3.066 3.066 0 00.723-1.745 3.066 3.066 0 012.812-2.812zm7.44 5.252a1 1 0 00-1.414-1.414L9 10.586 7.707 9.293a1 1 0 00-1.414 1.414l2 2a1 1 0 001.414 0l4-4z" clip-rule="evenodd"/></svg>
                        Trade licence checked
                    </span>
                </div>

                <p class="text-sm sm:text-base text-brand-100 leading-relaxed max-w-xl">
                    We checked this seller's trade licence before they could sell here. When you pay online, we hold the money until you receive your order.
                </p>

                <!-- Credentials Badges -->
                <div class="flex flex-wrap items-center gap-x-5 gap-y-2 pt-2 text-[0.8125rem] text-brand-100">
                    @if ($sellerProfile->trade_license_number)
                        <div class="flex items-center gap-1.5 tabular-nums ">
                            <span class="text-brand-200">Trade licence</span>
                            <strong class="text-white serial">{{ $sellerProfile->trade_license_number }}</strong>
                        </div>
                    @endif
                    @if ($sellerProfile->tax_id_number)
                        <div class="flex items-center gap-1.5 tabular-nums ">
                            <span class="text-brand-200">TIN</span>
                            <strong class="text-white serial">{{ $sellerProfile->tax_id_number }}</strong>
                        </div>
                    @endif
                    <div class="flex items-center gap-1.5 serial">
                        <span class="text-brand-200">{{ $totalActiveProducts }} products · selling since {{ $sellerProfile->created_at?->format('Y') }}</span>
                    </div>
                    <div class="flex items-center gap-1.5">
                        <span class="text-brand-200">Owner</span>
                        <span class="text-white font-semibold">{{ $sellerProfile->user?->name }}</span>
                    </div>
                </div>
            </div>

        </div>

    </div>

    <!-- Vacation Notice Banner -->
    @if ($sellerProfile->is_on_vacation)
        <div class="rounded-lg bg-amber-50 border border-amber-300 p-5 text-amber-950 flex items-start gap-4">
            <div class="space-y-1">
                <div class="flex items-center gap-2">
                    <h3 class="font-bold text-sm text-amber-950">This store is taking a break</h3>
                    <span class="px-2 py-0.5 rounded text-[10px] font-bold bg-amber-200 text-amber-800">
                        Orders paused
                    </span>
                </div>
                <p class="text-xs text-amber-800/90 leading-relaxed">
                    {{ $sellerProfile->vacation_message ?: 'This store is not taking new orders right now.' }}
                </p>
                @if ($sellerProfile->vacation_ends_at)
                    <div class="text-xs font-semibold text-amber-900 pt-0.5 flex items-center gap-1.5">
                        <svg class="w-4 h-4 text-amber-700" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z"/></svg>
                        Expected reopening: {{ \Carbon\Carbon::parse($sellerProfile->vacation_ends_at)->format('d M Y') }}
                    </div>
                @endif
                <div class="pt-1 text-[11px] text-amber-700 font-medium">
                    You can still look around. Ordering opens again when the store is back.
                </div>
            </div>
        </div>
    @endif

    <!-- Wholesale Buyer Incentive Banner -->
    @if (! $isWholesaleUser)
        <div class="p-4 rounded-lg bg-brand-50 border border-brand-200 text-xs text-brand-900 flex flex-col sm:flex-row sm:items-center justify-between gap-3">
            <div class="flex items-center gap-2">
                <svg class="w-5 h-5 text-brand-700 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
                <span>Buying in bulk from <strong>{{ $sellerProfile->store_name }}</strong> for your shop or salon? Business buyers get lower prices.</span>
            </div>
            <a href="{{ route('wholesale.upgrade') }}" class="font-bold underline text-brand-950 shrink-0 hover:text-brand-700">
                Apply for wholesale prices
            </a>
        </div>
    @endif

    <!-- Category Pills within this Store -->
    @if ($storeCategories->isNotEmpty())
        <div class="space-y-2">
            <div class="flex items-center justify-between">
                <h2 class="text-xs font-bold text-ink-600">Categories from this Supplier</h2>
                @if ($selectedCategoryId)
                    <button wire:click="selectCategory(null)" class="text-xs text-deal-600 font-semibold hover:underline">
                        Show All Categories
                    </button>
                @endif
            </div>
            <div class="flex items-center gap-2 overflow-x-auto pb-1 scrollbar-none">
                <button 
                    wire:click="selectCategory(null)" 
                    class="px-3.5 py-1.5 rounded-xl text-xs font-bold shrink-0 transition {{ is_null($selectedCategoryId) ? 'bg-ink-900 text-white' : 'bg-white border border-ink-200 text-ink-700 hover:bg-ink-50' }}"
                >
                    All Categories ({{ $totalActiveProducts }})
                </button>
                @foreach ($storeCategories as $cat)
                    <button 
                        wire:click="selectCategory({{ $cat->id }})" 
                        class="px-3.5 py-1.5 rounded-xl text-xs font-bold shrink-0 transition {{ $selectedCategoryId === $cat->id ? 'bg-brand-800 text-white' : 'bg-white border border-ink-200 text-ink-700 hover:bg-ink-50' }}"
                    >
                        {{ $cat->name }}
                    </button>
                @endforeach
            </div>
        </div>
    @endif

    <!-- Search & Channel Filters -->
    <div class="flex flex-col md:flex-row gap-4 justify-between items-stretch md:items-center pb-4 border-b border-ink-200">
        <div class="relative flex-1 max-w-md">
            <input 
                type="text" 
                wire:model.live.debounce.300ms="search" 
                placeholder="Search products in {{ $sellerProfile->store_name }}..." 
                class="w-full pl-10 pr-4 py-2 text-sm bg-white border border-ink-300 rounded-xl focus:ring-2 focus:ring-brand-700 focus:border-brand-700"
            />
            <svg class="w-4 h-4 text-ink-400 absolute left-3.5 top-3" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"/>
            </svg>
        </div>

        <div class="flex flex-wrap items-center gap-3">
            <span class="text-xs font-semibold text-ink-500">Channel View:</span>
            <button 
                wire:click="$set('channelFilter', 'all')" 
                class="px-3 py-1.5 rounded-lg text-xs font-medium transition {{ $channelFilter === 'all' ? 'bg-brand-800 text-white' : 'bg-white border border-ink-200 text-ink-700 hover:bg-ink-50' }}"
            >
                All Products
            </button>
            <button 
                wire:click="$set('channelFilter', 'retail')" 
                class="px-3 py-1.5 rounded-lg text-xs font-medium transition {{ $channelFilter === 'retail' ? 'bg-brand-800 text-white' : 'bg-white border border-ink-200 text-ink-700 hover:bg-ink-50' }}"
            >
                Retail Single Units
            </button>
            <button 
                wire:click="$set('channelFilter', 'wholesale')" 
                class="px-3 py-1.5 rounded-lg text-xs font-medium transition {{ $channelFilter === 'wholesale' ? 'bg-brand-800 text-white' : 'bg-white border border-ink-200 text-ink-700 hover:bg-ink-50' }}"
            >
                Wholesale Bulk Lots
            </button>
        </div>
    </div>

    <!-- Products Grid -->
    @if ($products->isEmpty())
        <div class="py-12 text-center text-sm text-ink-500 bg-white rounded-lg border border-ink-200 p-8">
            No products found matching your search criteria in this supplier's store.
        </div>
    @else
        <div class="product-sheet grid-cols-2 md:grid-cols-3 lg:grid-cols-4">
            @foreach ($products as $product)
                @php
                    $wholesalePrice = $product->prices->first(fn ($price) => $price->salesChannel?->slug === 'wholesale' && is_null($price->variation_id));
                @endphp
                <x-storefront.product-card :product="$product" :actions="false" wire:key="store-{{ $product->id }}">
                    @if ($isWholesaleUser && $wholesalePrice)
                        <x-slot:footer>
                            <div class="flex items-center justify-between gap-2 px-2.5 py-1.5 rounded-lg bg-emerald-50 text-[11px] text-emerald-800">
                                <span>Wholesale <strong class="tabular-nums">৳{{ number_format($wholesalePrice->unit_price, 2) }}</strong>{{ $product->unit?->symbol ? ' / '.$product->unit->symbol : '' }}</span>
                                <span class="font-semibold shrink-0">MOQ: {{ $wholesalePrice->min_quantity }}</span>
                            </div>
                        </x-slot:footer>
                    @elseif (! $isWholesaleUser && in_array($product->salesChannel?->slug, ['wholesale', 'both']))
                        <x-slot:footer>
                            <a href="{{ route('wholesale.upgrade') }}" class="flex items-center justify-between gap-2 px-2.5 py-1.5 rounded-lg bg-brand-50 text-[11px] text-brand-700 hover:bg-brand-100 transition">
                                <span>Bulk prices available</span>
                                <span class="font-bold shrink-0">Unlock</span>
                            </a>
                        </x-slot:footer>
                    @endif
                </x-storefront.product-card>
            @endforeach
        </div>
    @endif

    <!-- Pagination -->
    <div class="mt-8">
        {{ $products->links() }}
    </div>
</div>

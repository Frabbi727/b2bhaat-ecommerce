<div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 py-8 space-y-12">
    <div>
        <nav class="flex items-center gap-2 text-xs text-ink-500 mb-3" aria-label="Breadcrumb">
            <a href="{{ route('catalog.index') }}" class="hover:text-brand-700">Home</a>
            <span aria-hidden="true">/</span>
            <span class="text-ink-800 font-semibold">Flash Sales</span>
        </nav>
        <h1 class="text-2xl sm:text-3xl font-extrabold text-ink-900 tracking-tight">Flash Sales & Limited Deals</h1>
        <p class="text-sm text-ink-600 mt-1">Exclusive limited-time promotions with direct factory discounts.</p>
    </div>

    <!-- Live Campaigns -->
    @foreach ($liveSales as $sale)
        <section class="space-y-4" aria-label="{{ $sale->name }}">
            <x-storefront.flash-campaign-header
                :sale="$sale"
                :link="route('flash-sales.show', $sale->slug)"
                :link-label="'See all '.$sale->approved_products_count.' '.str('deal')->plural($sale->approved_products_count)"
            />

            @if ($sale->products->isNotEmpty())
                <div class="product-sheet grid-cols-2 md:grid-cols-3 lg:grid-cols-4">
                    @foreach ($sale->products as $product)
                        <x-storefront.product-card
                            :product="$product"
                            :actions="false"
                            :flash="true"
                            :remaining-units="$dealStock[$product->id]['remaining'] ?? null"
                            :stock-limit="$dealStock[$product->id]['limit'] ?? null"
                            wire:key="flash-{{ $sale->id }}-{{ $product->id }}"
                        />
                    @endforeach
                </div>
            @else
                <p class="px-1 text-sm text-ink-500">Deals for this campaign are being approved. Check back shortly.</p>
            @endif
        </section>
    @endforeach

    <!-- Upcoming Campaigns -->
    @if ($upcomingSales->isNotEmpty())
        <section class="space-y-5 pt-8 border-t border-ink-200" aria-labelledby="upcoming-heading">
            <h2 id="upcoming-heading" class="text-xl sm:text-2xl font-extrabold text-ink-900 tracking-tight flex items-center gap-2">
                <x-storefront.icon name="calendar" class="w-6 h-6 text-brand-700" />
                Upcoming Flash Deals
            </h2>

            <div class="grid grid-cols-1 md:grid-cols-2 gap-4 sm:gap-6">
                @foreach ($upcomingSales as $upcoming)
                    <a href="{{ route('flash-sales.show', $upcoming->slug) }}" class="group block rounded-lg bg-ink-900 p-5 sm:p-6 text-white border border-ink-800 hover:border-ink-600 transition space-y-4">
                        <div class="flex items-start justify-between gap-4 flex-wrap">
                            <div class="min-w-0">
                                <h3 class="text-lg font-bold text-white group-hover:text-deal-200">{{ $upcoming->name }}</h3>
                                @if ($upcoming->description)
                                    <p class="text-xs text-ink-300 mt-0.5">{{ $upcoming->description }}</p>
                                @endif
                            </div>
                            <x-storefront.flash-countdown :starts-at="$upcoming->starts_at" label="Starts in:" />
                        </div>

                        @if ($upcoming->products->isNotEmpty())
                            <div class="grid grid-cols-4 sm:grid-cols-6 gap-2">
                                @foreach ($upcoming->products as $product)
                                    <div class="rounded-xl overflow-hidden bg-ink-800 aspect-square border border-ink-700">
                                        <img src="{{ $product->primaryImage?->public_url ?? 'https://images.unsplash.com/photo-1593784991095-a205069470b6?w=600' }}" alt="{{ $product->title }}" title="{{ $product->title }}" class="w-full h-full object-cover opacity-80 group-hover:opacity-100 transition" loading="lazy"/>
                                    </div>
                                @endforeach
                            </div>
                        @endif
                    </a>
                @endforeach
            </div>
        </section>
    @endif

    @if ($liveSales->isEmpty() && $upcomingSales->isEmpty())
        <div class="text-center py-16 bg-white rounded-lg border border-ink-200 p-8">
            <h2 class="text-lg font-bold text-ink-900">No active flash sales right now</h2>
            <p class="mt-1 text-sm text-ink-500">Check back soon for new scheduled promotions and limited offers.</p>
            <a href="{{ route('catalog.index') }}" class="btn btn-primary mt-5">
                Browse All Products
            </a>
        </div>
    @endif
</div>

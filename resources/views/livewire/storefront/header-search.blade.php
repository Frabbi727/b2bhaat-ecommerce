<div
    class="relative w-full"
    x-data="{
        focused: false,
        active: -1,
        items() {
            return this.$refs.panel ? [...this.$refs.panel.querySelectorAll('[data-suggest]')] : [];
        },
        move(step) {
            const list = this.items();
            if (! list.length) { return; }
            this.active = (this.active + step + list.length) % list.length;
            list.forEach((el, i) => el.toggleAttribute('data-active', i === this.active));
            list[this.active].scrollIntoView({ block: 'nearest' });
        },
        choose(event) {
            const list = this.items();
            if (this.active >= 0 && list[this.active]) {
                event.preventDefault();
                list[this.active].click();
            }
        },
    }"
    x-on:livewire:navigated.window="active = -1"
    @click.outside="$wire.closeDropdown(); focused = false; active = -1"
>
    <form wire:submit.prevent="submitSearch" role="search" class="relative flex items-stretch h-12 rounded-lg bg-white ring-1 ring-ink-300 hover:ring-ink-500 focus-within:ring-2 focus-within:ring-brand-700 transition-shadow">
        <label for="header-search-input" class="sr-only">Search products, brands or sellers</label>
        <div class="relative flex-1 min-w-0">
            <svg class="absolute left-3.5 top-1/2 -translate-y-1/2 w-5 h-5 text-ink-500 pointer-events-none" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M21 21l-4.35-4.35M17 10.5a6.5 6.5 0 11-13 0 6.5 6.5 0 0113 0z"/></svg>
            <input
                id="header-search-input"
                type="search"
                wire:model.live.debounce.250ms="query"
                @focus="focused = true"
                @input="active = -1"
                @keydown.arrow-down.prevent="move(1)"
                @keydown.arrow-up.prevent="move(-1)"
                @keydown.enter="choose($event)"
                @keydown.escape="$wire.closeDropdown(); focused = false; active = -1; $el.blur()"
                placeholder="Search products, brands or sellers"
                enterkeyhint="search"
                role="combobox"
                aria-autocomplete="list"
                aria-controls="header-search-panel"
                :aria-expanded="{{ $isOpen ? 'true' : 'false' }} || (focused && ! $wire.query)"
                class="w-full h-full pl-11 pr-10 bg-transparent border-0 text-[0.9375rem] text-ink-950 placeholder:text-ink-500 focus:outline-none focus:ring-0 [&::-webkit-search-cancel-button]:hidden"
                style="outline: none"
                autocomplete="off"
            />
            <span wire:loading.delay wire:target="query" class="absolute right-3 top-1/2 -translate-y-1/2 w-4 h-4 rounded-full border-2 border-ink-200 border-t-brand-700 animate-spin" aria-hidden="true"></span>
            @if (!empty($query))
                <button
                    type="button"
                    wire:click="$set('query', '')"
                    wire:loading.remove
                    wire:target="query"
                    class="absolute right-1.5 top-1/2 -translate-y-1/2 grid place-items-center w-9 h-9 rounded-md text-ink-500 hover:text-ink-900 hover:bg-ink-100 cursor-pointer"
                    aria-label="Clear search"
                >
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12"/></svg>
                </button>
            @endif
        </div>

        <button
            type="submit"
            class="m-1 px-4 md:px-5 rounded-md bg-brand-800 hover:bg-brand-700 active:scale-[0.98] text-white font-bold text-sm flex items-center gap-2 transition shrink-0 cursor-pointer"
            aria-label="Search"
        >
            <svg class="w-4 h-4 md:hidden" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M21 21l-4.35-4.35M17 10.5a6.5 6.5 0 11-13 0 6.5 6.5 0 0113 0z"/></svg>
            <span class="hidden md:inline">Search</span>
        </button>
    </form>

    @if ($isOpen)
        <div
            id="header-search-panel"
            x-ref="panel"
            x-transition:enter="transition ease-out duration-150"
            x-transition:enter-start="opacity-0 -translate-y-1"
            x-transition:enter-end="opacity-100 translate-y-0"
            class="menu-sheet absolute left-0 right-0 max-sm:-left-4 max-sm:-right-4 max-sm:rounded-none max-sm:border-x-0 top-full mt-2 overflow-hidden z-50"
            role="listbox"
            aria-label="Search suggestions"
        >
            @if ($categoryResults->isNotEmpty())
                <div class="px-4 pt-3 pb-3 border-b border-ink-100">
                    <div class="text-xs font-semibold text-ink-500 mb-2">Categories</div>
                    <div class="flex flex-wrap gap-1.5">
                        @foreach ($categoryResults as $c)
                            <a
                                href="{{ route('catalog.index', ['category' => $c->id]) }}"
                                data-suggest
                                role="option"
                                class="inline-flex items-center h-8 px-3 rounded-md ring-1 ring-ink-200 text-[0.8125rem] font-semibold text-ink-800 hover:ring-brand-700 hover:text-brand-800 data-active:ring-2 data-active:ring-brand-700 transition"
                            >
                                {{ $c->name }}
                            </a>
                        @endforeach
                    </div>
                </div>
            @endif

            <div class="max-h-[min(24rem,60dvh)] overflow-y-auto overscroll-contain py-1">
                @forelse ($results as $item)
                    @php
                        $img = $item->primaryImage?->public_url ?? 'https://images.unsplash.com/photo-1522337360788-8b13dee7a37e?w=100';
                    @endphp
                    <a
                        href="{{ route('catalog.show', $item->slug) }}"
                        data-suggest
                        role="option"
                        class="sm:mx-1 px-4 sm:px-3 py-2.5 flex items-start sm:items-center gap-3 rounded-md hover:bg-ink-50 data-active:bg-brand-50 transition group"
                    >
                        <span class="w-12 h-12 rounded-md bg-ink-100 overflow-hidden shrink-0">
                            <img src="{{ $img }}" alt="" class="w-full h-full object-cover" loading="lazy"/>
                        </span>
                        <span class="min-w-0 flex-1">
                            <span class="block text-sm font-semibold leading-snug text-ink-950 line-clamp-2 sm:line-clamp-1 group-hover:text-brand-800">{{ $item->title }}</span>
                            <span class="lot-line block mt-0.5 break-words sm:truncate">
                                @if ($item->brand){{ $item->brand->name }}@endif
                                @if ($item->brand && ($item->model_number || $item->sku)) / @endif
                                @if ($item->model_number)Model {{ $item->model_number }}@elseif ($item->sku)SKU {{ $item->sku }}@endif
                            </span>
                        </span>
                        <span class="text-right shrink-0">
                            <span class="block denomination text-[0.9375rem] text-ink-950">৳{{ number_format($item->effective_selling_price, 0) }}</span>
                            @if ($item->discount_percentage)
                                <span class="mt-0.5 flex items-center justify-end gap-1.5">
                                    <span class="text-[11px] text-ink-500 line-through tabular-nums">৳{{ number_format((float) $item->regular_price, 0) }}</span>
                                    <span class="stamp stamp-deal !h-4 !px-1 !text-[10px]">−{{ $item->discount_percentage }}%</span>
                                </span>
                            @endif
                        </span>
                    </a>
                @empty
                    <div class="px-5 py-8 text-center">
                        <p class="text-sm font-semibold text-ink-900">Nothing matches &ldquo;{{ $query }}&rdquo;</p>
                        <p class="mt-1 text-[0.8125rem] text-ink-600">Check the spelling, or try a shorter word like a brand or product type.</p>
                    </div>
                @endforelse
            </div>

            @if ($results->isNotEmpty())
                <button
                    type="button"
                    wire:click="submitSearch"
                    data-suggest
                    class="w-full flex items-center justify-between px-4 py-3 border-t border-ink-100 bg-ink-50 text-[0.8125rem] font-bold text-brand-800 hover:bg-brand-50 data-active:bg-brand-50 cursor-pointer"
                >
                    <span class="truncate">See every result for &ldquo;{{ $query }}&rdquo;</span>
                    <kbd class="hidden sm:inline text-[11px] font-semibold text-ink-500">Enter</kbd>
                </button>
            @endif
        </div>
    @elseif (empty($query) && $allCategories->isNotEmpty())
        <div
            x-show="focused"
            x-cloak
            x-ref="panel"
            id="header-search-panel"
            x-transition:enter="transition ease-out duration-150"
            x-transition:enter-start="opacity-0 -translate-y-1"
            x-transition:enter-end="opacity-100 translate-y-0"
            class="menu-sheet absolute left-0 right-0 top-full mt-2 p-4 z-50"
        >
            <div class="text-xs font-semibold text-ink-500 mb-2.5">Jump to a category</div>
            <div class="flex flex-wrap gap-1.5">
                @foreach ($allCategories as $shortcutCategory)
                    <a
                        href="{{ route('catalog.index', ['category' => $shortcutCategory->id]) }}"
                        data-suggest
                        class="inline-flex items-center h-9 px-3 rounded-md ring-1 ring-ink-200 hover:ring-brand-700 hover:text-brand-800 data-active:ring-2 data-active:ring-brand-700 text-[0.8125rem] font-semibold text-ink-800 transition"
                    >
                        {{ $shortcutCategory->name }}
                    </a>
                @endforeach
            </div>
        </div>
    @endif
</div>

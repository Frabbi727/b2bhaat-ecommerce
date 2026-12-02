{{-- The deal-ink campaign band used by the flash sale pages. Pass a heading level with :as (h1 on a sale page, h2 in the list). --}}
@props(['sale', 'as' => 'h2', 'link' => null, 'linkLabel' => null])

<div {{ $attributes->class('relative overflow-hidden rounded-xl bg-deal-800 px-5 py-6 sm:px-8 sm:py-7 text-white') }}>
    <div class="guilloche absolute -right-24 -top-24 w-[26rem] h-[26rem] text-deal-700 pointer-events-none" aria-hidden="true"></div>
    <div class="relative flex flex-col md:flex-row md:items-end justify-between gap-5">
        <div class="min-w-0">
            <{{ $as }} class="display text-[clamp(1.5rem,1.1rem+1.6vw,2.25rem)] text-white">{{ $sale->name }}</{{ $as }}>
            <span class="mt-2 inline-flex items-center gap-1.5 text-[0.8125rem] font-bold text-deal-100">
                <span class="w-2 h-2 rounded-full bg-white animate-pulse" aria-hidden="true"></span>
                Live now
            </span>
            @if ($sale->description)
                <p class="mt-2 max-w-xl text-sm text-deal-100">{{ $sale->description }}</p>
            @endif
        </div>

        <div class="flex flex-wrap items-center gap-x-5 gap-y-3 shrink-0">
            <x-storefront.flash-countdown :ends-at="$sale->ends_at" label="Ends in:" />
            @if ($link)
                <a href="{{ $link }}" class="text-sm font-bold text-white underline underline-offset-4 decoration-white/50 hover:decoration-white">{{ $linkLabel }}</a>
            @endif
        </div>
    </div>
</div>

<a
    href="{{ route('cart.index') }}"
    class="group relative inline-flex items-center gap-2.5 h-11 pl-2.5 pr-3 rounded-lg text-ink-900 hover:bg-ink-100 transition"
    aria-label="Cart, {{ $count }} {{ str('item')->plural($count) }}"
>
    <span class="relative">
        <svg class="w-6 h-6" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M3 4h2l2.2 10.2a1 1 0 001 .8h9.4a1 1 0 001-.76L20.5 8H6.2"/><circle cx="9" cy="19.5" r="1.4"/><circle cx="17" cy="19.5" r="1.4"/></svg>
        <span
            wire:key="cart-tally-{{ $count }}"
            class="{{ $count > 0 ? 'animate-tick' : '' }} absolute -top-1.5 -right-2 grid place-items-center min-w-[1.25rem] h-5 px-1 rounded-full text-[11px] font-extrabold tabular-nums ring-2 ring-white {{ $count > 0 ? 'bg-brand-800 text-white' : 'bg-ink-200 text-ink-600' }}"
        >{{ $count }}</span>
    </span>
    <span class="hidden lg:flex flex-col items-start leading-tight">
        <span class="text-[11px] font-medium text-ink-500">Cart</span>
        <span class="text-[0.8125rem] font-bold tabular-nums">{{ $count > 0 ? '৳'.number_format($subtotal, 0) : 'Empty' }}</span>
    </span>
</a>

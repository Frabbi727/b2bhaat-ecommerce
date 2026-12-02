<div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 pt-6 sm:pt-8 pb-16">
    <div class="section-head">
        <div>
            <h1 class="display text-[clamp(1.75rem,1.4rem+1.4vw,2.5rem)] text-ink-950">Your cart</h1>
            <p class="mt-1 text-sm text-ink-600">Check your items and quantities, then go to checkout.</p>
        </div>

        @if (! empty($items))
            <button
                type="button"
                wire:click="clearCart" wire:confirm="Remove all items from your cart?"
                class="shrink-0 h-10 px-1 text-[0.8125rem] font-semibold text-ink-700 hover:text-deal-700 underline underline-offset-4 cursor-pointer"
            >
                Remove all items
            </button>
        @endif
    </div>

    @if ($errorMessage)
        <div class="mb-6 flex items-start gap-2.5 p-4 rounded-md bg-deal-50 ring-1 ring-deal-200 text-deal-800 text-sm font-semibold" role="alert">
            <svg class="w-5 h-5 shrink-0" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M12 8v4m0 4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
            <span>{{ $errorMessage }}</span>
        </div>
    @endif

    @if ($couponSuccessMessage)
        <div class="mb-6 flex items-center justify-between gap-3 p-4 rounded-md bg-emerald-50 ring-1 ring-emerald-200 text-emerald-900 text-sm font-semibold" role="status">
            <span class="flex items-center gap-2.5">
                <svg class="w-5 h-5 shrink-0 text-emerald-700" fill="none" stroke="currentColor" stroke-width="2.2" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7"/></svg>
                {{ $couponSuccessMessage }}
            </span>
            <button type="button" wire:click="removeCoupon" class="shrink-0 underline underline-offset-4 font-bold hover:text-emerald-700 cursor-pointer">Remove</button>
        </div>
    @endif

    @if ($couponErrorMessage)
        <div class="mb-6 flex items-start gap-2.5 p-4 rounded-md bg-deal-50 ring-1 ring-deal-200 text-deal-800 text-sm font-semibold" role="alert">
            <svg class="w-5 h-5 shrink-0" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M12 8v4m0 4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
            <span>{{ $couponErrorMessage }}</span>
        </div>
    @endif

    @if (empty($items))
        <div class="relative overflow-hidden py-16 px-6 text-center rounded-lg bg-white ring-1 ring-ink-200">
            <div class="guilloche absolute left-1/2 -translate-x-1/2 -top-48 w-[30rem] h-[30rem] text-ink-100 pointer-events-none" aria-hidden="true"></div>
            <div class="relative space-y-3">
                <h2 class="text-xl font-extrabold text-ink-950" style="font-stretch: 112%">Your cart is empty</h2>
                <p class="text-sm text-ink-600 max-w-sm mx-auto">Find something you like and add it to your cart.</p>
                <a href="{{ route('catalog.index') }}" class="btn btn-primary mt-3">Start shopping</a>
            </div>
        </div>
    @else
        <div class="grid grid-cols-1 lg:grid-cols-12 gap-8 lg:gap-10 items-start">
            <!-- Items -->
            <div class="lg:col-span-8 space-y-5">
                <!-- Mix & Match offers: one block per seller offer, combined units and the next tier -->
                @foreach ($offerGroups as $group)
                    @php
                        $groupPercent = \App\Services\Promotions\MixMatchPricing::formatPercent($group['percent']);
                        $showsPercent = $group['percent'] > 0 && $group['saving'] > 0;
                        $groupProgress = $group['next_min_quantity'] ? min(100, (int) round(100 * $group['quantity'] / $group['next_min_quantity'])) : 100;
                    @endphp
                    <div wire:key="offer-group-{{ $group['offer_id'] }}-{{ $group['channel'] }}" class="p-4 rounded-lg bg-white ring-1 ring-ink-200 space-y-2.5">
                        <div class="flex flex-wrap items-start justify-between gap-x-3 gap-y-1">
                            <div class="min-w-0">
                                <div class="flex flex-wrap items-center gap-2">
                                    <span class="stamp stamp-brand">Mix &amp; Match</span>
                                    <span class="text-sm font-bold text-ink-950">{{ $group['name'] }} · {{ $group['seller_name'] }}</span>
                                    @if ($group['channel'] === 'wholesale')
                                        <span class="stamp stamp-line">Wholesale</span>
                                    @endif
                                </div>
                                <p class="mt-1 text-[0.8125rem] font-semibold text-ink-800 tabular-nums">
                                    {{ $group['quantity'] }} eligible units{{ $showsPercent ? ' · '.$groupPercent.'% off' : '' }}
                                    @if ($group['saving'] > 0)
                                        <span class="text-emerald-800">· You save ৳{{ number_format($group['saving'], 2) }}</span>
                                    @endif
                                </p>
                            </div>
                            <a href="{{ route('mix-match.show', $group['offer_id']) }}" class="shrink-0 text-link text-[0.8125rem]">See eligible products</a>
                        </div>
                        <div class="w-full bg-ink-100 rounded-full h-1.5 overflow-hidden" role="meter" aria-label="Units towards the next discount" aria-valuemin="0" aria-valuemax="100" aria-valuenow="{{ $groupProgress }}">
                            <div class="h-1.5 rounded-full transition-all duration-500 {{ $group['next_min_quantity'] ? 'bg-brand-700' : 'bg-emerald-600' }}" style="width: {{ $groupProgress }}%"></div>
                        </div>
                        <p class="text-[0.8125rem] font-semibold {{ $group['next_min_quantity'] ? 'text-ink-900' : 'text-emerald-800' }}">
                            @if ($group['next_min_quantity'])
                                Add {{ $group['units_to_next'] }} more to get {{ \App\Services\Promotions\MixMatchPricing::formatPercent($group['next_percent']) }}% off
                            @else
                                Top discount unlocked: {{ $groupPercent }}% off
                            @endif
                        </p>
                    </div>
                @endforeach

                @php
                    $shortfallShown = [];
                    $offerNames = collect($offerGroups)->pluck('name', 'offer_id');
                @endphp
                <ul class="border-t border-ink-200" aria-label="Items in your cart">
                    @foreach ($items as $item)
                        @php
                            $lineTotal = $item['unit_price'] * $item['quantity'];
                            $flashOriginalPrice = ($item['flash_sale_product_id'] ?? null) && ($item['original_unit_price'] ?? null) > $item['unit_price']
                                ? (float) $item['original_unit_price']
                                : null;
                            $offerOriginalPrice = ($item['mix_match_percent'] ?? null) !== null && ($item['original_unit_price'] ?? null) > $item['unit_price']
                                ? (float) $item['original_unit_price']
                                : null;
                            $isWholesale = $item['sales_channel_slug'] === 'wholesale';
                            $shortfall = $isWholesale && ! ($item['is_quoted'] ?? false) && ! isset($shortfallShown[$item['product_id']])
                                ? ($wholesaleShortfalls[$item['product_id']] ?? null)
                                : null;
                            if ($shortfall) {
                                $shortfallShown[$item['product_id']] = true;
                            }
                        @endphp
                        <li wire:key="cart-line-{{ $item['key'] }}" class="py-5 border-b border-ink-200 flex gap-4">
                            <a href="{{ route('catalog.show', $item['product_slug']) }}" class="w-20 h-20 sm:w-28 sm:h-28 shrink-0 rounded-md bg-white ring-1 ring-ink-200 overflow-hidden" tabindex="-1" aria-hidden="true">
                                @if ($productImages[$item['product_id']] ?? null)
                                    <img src="{{ $productImages[$item['product_id']] }}" alt="" class="w-full h-full object-cover" loading="lazy"/>
                                @endif
                            </a>

                            <div class="flex-1 min-w-0 flex flex-col md:flex-row md:items-start gap-3 md:gap-6">
                                <div class="flex-1 min-w-0 space-y-1.5">
                                    <div class="flex flex-wrap items-center gap-x-3 gap-y-1 lot-line">
                                        <span class="{{ $isWholesale ? '!text-foil-700' : '!text-brand-700' }} font-bold">{{ $isWholesale ? 'Wholesale' : 'Retail' }}</span>
                                        <span>Sold by {{ $item['seller_name'] }}</span>
                                    </div>
                                    <h2 class="text-[0.9375rem] font-semibold text-ink-950 leading-snug line-clamp-2">
                                        <a href="{{ route('catalog.show', $item['product_slug']) }}" class="hover:underline decoration-ink-300">{{ $item['product_title'] }}</a>
                                    </h2>

                                    @if ($item['attributes_summary'])
                                        <p class="text-[0.8125rem] text-ink-600">{{ $item['attributes_summary'] }}</p>
                                    @endif

                                    <p class="flex flex-wrap items-baseline gap-x-2 text-[0.8125rem] text-ink-700 tabular-nums">
                                        <span>৳{{ number_format($item['unit_price'], 2) }} each</span>
                                        @if ($wholesaleTierLabels[$item['key']] ?? null)
                                            <span class="stamp stamp-line !text-foil-700">{{ $wholesaleTierLabels[$item['key']] }}</span>
                                        @endif
                                        @if ($flashOriginalPrice ?? $offerOriginalPrice)
                                            <span class="text-ink-500 line-through">৳{{ number_format($flashOriginalPrice ?? $offerOriginalPrice, 2) }}</span>
                                        @endif
                                    </p>

                                    @if ($flashOriginalPrice)
                                        <p class="inline-flex items-center gap-1 text-[0.8125rem] font-semibold text-deal-700">
                                            <x-storefront.icon name="bolt" class="w-3.5 h-3.5" />
                                            Flash deal price · you save <span class="tabular-nums">৳{{ number_format(($flashOriginalPrice - $item['unit_price']) * $item['quantity'], 0) }}</span>
                                        </p>
                                    @elseif ($offerOriginalPrice)
                                        <p class="flex flex-wrap items-center gap-1.5 text-[0.8125rem] font-semibold text-emerald-800">
                                            <span class="stamp stamp-brand">Mix &amp; Match: {{ $offerNames[$item['mix_match_offer_id']] ?? 'Offer' }} ({{ \App\Services\Promotions\MixMatchPricing::formatPercent($item['mix_match_percent']) }}% off)</span>
                                            <span class="tabular-nums">you save ৳{{ number_format(($offerOriginalPrice - $item['unit_price']) * $item['quantity'], 2) }}</span>
                                        </p>
                                    @elseif (($item['mix_match_offer_id'] ?? null) !== null)
                                        <p class="flex flex-wrap items-center gap-1.5 text-[0.8125rem] text-ink-700">
                                            <span class="stamp stamp-line">Mix &amp; Match: {{ $offerNames[$item['mix_match_offer_id']] ?? 'Offer' }}</span>
                                            <span>counts toward discount target</span>
                                        </p>
                                    @endif

                                    @if ($shortfall)
                                        <p class="mt-1 px-3 py-2 rounded-md bg-amber-50 ring-1 ring-amber-300 text-[0.8125rem] font-semibold text-amber-950" role="status">
                                            Wholesale minimum for this product is {{ $shortfall['moq'] }} units, all options together. You have {{ $shortfall['quantity'] }}. Add {{ $shortfall['moq'] - $shortfall['quantity'] }} more to check out.
                                        </p>
                                    @endif
                                </div>

                                <div class="flex items-center justify-between md:flex-col md:items-end gap-3">
                                    <span class="denomination text-lg text-ink-950 md:order-first">
                                        <span class="sr-only">Total</span>
                                        ৳{{ number_format($lineTotal, 2) }}
                                    </span>
                                    <div class="flex items-center gap-1">
                                        <div class="stepper !h-10" role="group" aria-label="Quantity">
                                            <button type="button" wire:click="updateQuantity('{{ $item['key'] }}', {{ $item['quantity'] - 1 }})" aria-label="Decrease quantity" class="!w-10">
                                                <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" d="M5 12h14"/></svg>
                                            </button>
                                            <span aria-live="polite" class="!w-11">{{ $item['quantity'] }}</span>
                                            <button type="button" wire:click="updateQuantity('{{ $item['key'] }}', {{ $item['quantity'] + 1 }})" aria-label="Increase quantity" class="!w-10">
                                                <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" d="M12 5v14M5 12h14"/></svg>
                                            </button>
                                        </div>
                                        <button
                                            type="button"
                                            wire:click="moveToWishlist('{{ $item['key'] }}', {{ $item['product_id'] }})"
                                            class="grid place-items-center w-10 h-10 rounded-md text-ink-600 hover:text-ink-950 hover:bg-white transition cursor-pointer"
                                            title="Save for later" aria-label="Save for later"
                                        >
                                            <svg class="w-[1.125rem] h-[1.125rem]" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M12 20.25s-7.5-4.6-7.5-10.1A4.15 4.15 0 0112 7.6a4.15 4.15 0 017.5 2.55c0 5.5-7.5 10.1-7.5 10.1z"/></svg>
                                        </button>
                                        <button
                                            type="button"
                                            wire:click="removeItem('{{ $item['key'] }}')"
                                            class="grid place-items-center w-10 h-10 rounded-md text-ink-600 hover:text-deal-700 hover:bg-white transition cursor-pointer"
                                            title="Remove" aria-label="Remove"
                                        >
                                            <svg class="w-[1.125rem] h-[1.125rem]" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M4 7h16M10 11v6M14 11v6M5 7l1 12a2 2 0 002 2h8a2 2 0 002-2l1-12M9 7V4h6v3"/></svg>
                                        </button>
                                    </div>
                                </div>
                            </div>
                        </li>
                    @endforeach
                </ul>

                <a href="{{ route('catalog.index') }}" class="text-link text-sm inline-block">Continue shopping</a>
            </div>

            <!-- Summary -->
            <aside class="lg:col-span-4 lg:sticky lg:top-36 space-y-4" aria-label="Order summary">
                <div class="rounded-lg bg-white ring-1 ring-ink-200 overflow-hidden">
                    <div class="p-5 space-y-4">
                        <h2 class="text-lg font-extrabold text-ink-950" style="font-stretch: 112%">Summary</h2>

                        <dl class="space-y-2.5 text-sm">
                            <div class="flex justify-between gap-3">
                                <dt class="text-ink-600">Items</dt>
                                <dd class="font-semibold text-ink-950 tabular-nums">{{ $itemCount }}</dd>
                            </div>
                            <div class="flex justify-between gap-3">
                                <dt class="text-ink-600">Subtotal</dt>
                                <dd class="font-semibold text-ink-950 tabular-nums">৳{{ number_format($subtotal, 2) }}</dd>
                            </div>
                            @php
                                $flashSavings = collect($items)->sum(fn ($line) => ($line['flash_sale_product_id'] ?? null) && ($line['original_unit_price'] ?? null) > $line['unit_price']
                                    ? ($line['original_unit_price'] - $line['unit_price']) * $line['quantity']
                                    : 0);
                            @endphp
                            @if ($flashSavings > 0)
                                <div class="flex justify-between gap-3 text-deal-700">
                                    <dt>Flash deal savings (included)</dt>
                                    <dd class="font-semibold tabular-nums">৳{{ number_format($flashSavings, 2) }}</dd>
                                </div>
                            @endif
                            @if ($mixMatchSaving > 0)
                                <div class="flex justify-between gap-3 text-brand-800">
                                    <dt>Mix &amp; Match (included)</dt>
                                    <dd class="font-semibold tabular-nums">You save ৳{{ number_format($mixMatchSaving, 2) }}</dd>
                                </div>
                            @endif
                            @if ($discountAmount > 0)
                                <div class="flex justify-between gap-3 text-emerald-800">
                                    <dt>Coupon ({{ $appliedCoupon['code'] ?? '' }})</dt>
                                    <dd class="font-semibold tabular-nums">-৳{{ number_format($discountAmount, 2) }}</dd>
                                </div>
                            @endif
                            <div class="pt-2.5 border-t border-ink-100 space-y-1.5">
                                <dt class="text-ink-600">Delivery</dt>
                                @foreach ($shippingByZone as $zone => $quote)
                                    <dd class="flex justify-between gap-3 pl-3">
                                        <span class="text-ink-600">{{ \App\Services\Logistics\ShippingCalculatorService::ZONE_LABELS[$zone] }}</span>
                                        <span class="font-semibold text-ink-950 tabular-nums">
                                            @if ($quote['total_shipping'] <= 0)
                                                <strong class="text-emerald-800">Free</strong>
                                            @else
                                                ৳{{ number_format($quote['total_shipping'], 0) }}
                                            @endif
                                        </span>
                                    </dd>
                                @endforeach
                            </div>
                        </dl>

                        <div class="pt-4 border-t-2 border-ink-950 space-y-1">
                            <div class="flex justify-between items-baseline gap-3">
                                <span class="text-sm font-bold text-ink-950">Estimated total</span>
                                <span class="denomination text-[1.75rem] text-ink-950">৳{{ number_format($estimatedTotal, 2) }}</span>
                            </div>
                            <p class="text-xs text-ink-600">Includes Inside Dhaka delivery. You will see the exact fee for your area at checkout.</p>
                        </div>

                        <a href="{{ route('checkout.index') }}" class="btn btn-lg btn-primary w-full">Go to checkout</a>
                        <p class="flex items-center justify-center gap-2 text-xs text-ink-600">
                            <svg class="w-4 h-4 shrink-0 text-brand-700" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M12 3l7 3v5c0 4.5-3 8.3-7 10-4-1.7-7-5.5-7-10V6l7-3z"/></svg>
                            Your payment is held until delivery.
                        </p>
                    </div>

                    <!-- Free delivery progress (per seller: each seller ships and prices their own parcel) -->
                    <div class="p-5 bg-ink-50 border-t border-ink-200 space-y-3">
                        @foreach ($shippingByZone['inside_dhaka']['vendors'] as $vendor)
                            @php
                                $progressPercentage = $vendor['threshold'] > 0 ? min(100, (int) round(($vendor['subtotal'] / $vendor['threshold']) * 100)) : 100;
                            @endphp
                            <div class="space-y-1.5">
                                <div class="flex items-center justify-between gap-2 text-[0.8125rem] font-semibold">
                                    @if ($vendor['is_free'])
                                        <span class="text-emerald-800">Free delivery from {{ $vendor['store_name'] }}</span>
                                        <span class="text-emerald-800 tabular-nums">100%</span>
                                    @else
                                        <span class="text-ink-800">Add ৳{{ number_format($vendor['remaining_for_free'], 0) }} more from {{ $vendor['store_name'] }} for free delivery</span>
                                        <span class="text-ink-700 tabular-nums">{{ $progressPercentage }}%</span>
                                    @endif
                                </div>
                                <div class="w-full bg-ink-200 rounded-full h-1.5 overflow-hidden">
                                    <div class="h-1.5 rounded-full transition-all duration-500 {{ $vendor['is_free'] ? 'bg-emerald-600' : 'bg-brand-700' }}" style="width: {{ $progressPercentage }}%"></div>
                                </div>
                            </div>
                        @endforeach
                        <p class="text-xs text-ink-600">Each seller sends their own parcel. Delivery is free when your order from that seller reaches their free-delivery amount.</p>
                    </div>
                </div>

                <!-- Coupon -->
                <div class="p-5 rounded-lg bg-white ring-1 ring-ink-200 space-y-3">
                    <h2 class="text-sm font-bold text-ink-950">Coupon</h2>

                    @if ($appliedCoupon)
                        <div class="flex items-center justify-between gap-3 p-3 rounded-md bg-emerald-50 ring-1 ring-emerald-200 text-emerald-900 text-sm">
                            <div>
                                <span class="font-bold tracking-wide uppercase serial">{{ $appliedCoupon['code'] }}</span>
                                <span class="block text-[0.8125rem]">Applied: ৳{{ number_format($discountAmount, 2) }} discount</span>
                            </div>
                            <button type="button" wire:click="removeCoupon" class="btn btn-sm btn-outline">Remove</button>
                        </div>
                    @else
                        <form wire:submit.prevent="applyCoupon" class="flex gap-2">
                            <label for="cart-coupon" class="sr-only">Coupon code</label>
                            <input id="cart-coupon" type="text" wire:model="couponCode" placeholder="Coupon code" autocomplete="off" class="flex-1 min-w-0 h-11 px-3 uppercase text-sm rounded-md border"/>
                            <button type="submit" wire:loading.attr="disabled" wire:target="applyCoupon" class="btn btn-ink">Apply</button>
                        </form>
                    @endif
                </div>
            </aside>
        </div>
    @endif
</div>

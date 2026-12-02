<div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 pt-6 sm:pt-8 pb-16">
    <div class="section-head">
        <div>
            <h1 class="display text-[clamp(1.75rem,1.4rem+1.4vw,2.5rem)] text-ink-950">Checkout</h1>
            <p class="mt-1 text-sm text-ink-600">Items from different sellers arrive in separate parcels.</p>
        </div>
        <a href="{{ route('cart.index') }}" class="text-link text-sm shrink-0">Back to cart</a>
    </div>

    @if ($errorMessage)
        <div class="mb-6 flex items-start gap-2.5 p-4 rounded-md bg-deal-50 ring-1 ring-deal-200 text-deal-800 text-sm font-semibold" role="alert">
            <svg class="w-5 h-5 shrink-0" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M12 8v4m0 4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
            <span>{{ $errorMessage }}</span>
        </div>
    @endif

    @if ($guestCheckoutBlocked)
        <div class="max-w-md mx-auto p-6 sm:p-8 rounded-lg bg-white ring-1 ring-ink-200 text-center space-y-4">
            <p class="text-base font-bold text-ink-950">Please sign in or create an account to place your order.</p>
            <p class="text-sm text-ink-600">Your cart is saved. You will come back here after signing in.</p>
            <div class="flex flex-col sm:flex-row gap-2 justify-center">
                <a href="{{ route('login', ['redirect' => '/checkout']) }}" class="btn btn-primary">Sign in</a>
                <a href="{{ route('register', ['redirect' => '/checkout']) }}" class="btn btn-outline">Create account</a>
            </div>
        </div>
    @else
    @guest
        <p class="mb-6 px-4 py-3 rounded-md bg-white ring-1 ring-ink-200 text-sm text-ink-700">
            Have an account? <a href="{{ route('login', ['redirect' => '/checkout']) }}" class="text-link">Sign in</a> to use your saved addresses. Or just fill in the form below: no password needed, we will text you a code to confirm your order.
        </p>
    @endguest

    @php
        $storeConfig = app(\App\Services\Settings\StoreConfigurationService::class);
        $fieldClass = 'w-full h-11 px-3 rounded-md border text-sm';
        $errorClass = 'mt-1 block text-[0.8125rem] font-semibold text-deal-700';
    @endphp

    <form wire:submit="placeOrder" class="grid grid-cols-1 lg:grid-cols-12 gap-8 lg:gap-10 items-start">
        <div class="lg:col-span-7 space-y-6">
            <!-- Step 1: delivery address -->
            <section class="rounded-lg bg-white ring-1 ring-ink-200" aria-labelledby="checkout-step-address">
                <div class="flex items-center justify-between gap-3 px-5 sm:px-6 py-4 border-b border-ink-200">
                    <h2 id="checkout-step-address" class="flex items-center gap-3 text-base font-extrabold text-ink-950" style="font-stretch: 110%">
                        <span class="grid place-items-center w-7 h-7 rounded-full bg-ink-950 text-white text-[0.8125rem] font-bold tabular-nums">1</span>
                        Delivery address
                    </h2>
                    @auth
                        <a href="{{ route('customer.addresses') }}" class="text-link text-[0.8125rem]">Manage addresses</a>
                    @endauth
                </div>

                <div class="p-5 sm:p-6 space-y-5">
                    @if ($savedAddresses->isNotEmpty())
                        <fieldset class="space-y-2">
                            <legend class="text-sm font-bold text-ink-950">Deliver to a saved address</legend>
                            <div class="grid grid-cols-1 sm:grid-cols-2 gap-2.5">
                                @foreach ($savedAddresses as $addr)
                                    <button
                                        type="button"
                                        wire:click="selectSavedAddress({{ $addr->id }})"
                                        class="p-3.5 rounded-md text-left text-sm transition cursor-pointer {{ $selectedAddressId === $addr->id ? 'ring-2 ring-ink-950 bg-white' : 'ring-1 ring-ink-200 bg-white hover:ring-ink-500' }}"
                                        aria-pressed="{{ $selectedAddressId === $addr->id ? 'true' : 'false' }}"
                                    >
                                        <span class="flex items-center justify-between gap-2 font-bold text-ink-950">
                                            <span class="truncate">{{ $addr->address_title ?: 'Saved Address' }}</span>
                                            @if ($selectedAddressId === $addr->id)
                                                <span class="stamp bg-ink-950 text-white">Selected</span>
                                            @elseif ($addr->is_default)
                                                <span class="stamp stamp-line">Default</span>
                                            @endif
                                        </span>
                                        <span class="block mt-1 text-ink-700">{{ $addr->recipient_name }} · {{ $addr->recipient_phone }}</span>
                                        <span class="block mt-0.5 text-[0.8125rem] text-ink-600 truncate">{{ $addr->street_address }}, {{ $addr->city }}</span>
                                    </button>
                                @endforeach

                                <button
                                    type="button"
                                    wire:click="selectSavedAddress(null)"
                                    class="min-h-20 p-3.5 rounded-md border-2 border-dashed text-sm font-semibold flex items-center justify-center gap-2 transition cursor-pointer {{ is_null($selectedAddressId) ? 'border-ink-950 text-ink-950' : 'border-ink-300 text-ink-700 hover:border-ink-600' }}"
                                    aria-pressed="{{ is_null($selectedAddressId) ? 'true' : 'false' }}"
                                >
                                    <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2.2" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" d="M12 5v14M5 12h14"/></svg>
                                    Use a new address
                                </button>
                            </div>
                        </fieldset>
                    @endif

                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-4 text-sm">
                        <div>
                            <label for="checkout-name" class="block font-semibold text-ink-800 mb-1">Full name *</label>
                            <input id="checkout-name" type="text" autocomplete="name" wire:model="recipientName" class="{{ $fieldClass }}" @error('recipientName') aria-invalid="true" @enderror/>
                            @error('recipientName') <span class="{{ $errorClass }}">{{ $message }}</span> @enderror
                        </div>

                        <div>
                            <label for="checkout-phone" class="block font-semibold text-ink-800 mb-1">Mobile number *</label>
                            <input id="checkout-phone" type="tel" inputmode="numeric" autocomplete="tel" placeholder="e.g. 01712345678" wire:model="recipientPhone" class="{{ $fieldClass }} tabular-nums" @error('recipientPhone') aria-invalid="true" @enderror/>
                            @error('recipientPhone') <span class="{{ $errorClass }}">{{ $message }}</span> @enderror
                        </div>

                        <div class="sm:col-span-2">
                            <div class="flex flex-wrap items-baseline justify-between gap-x-3 mb-1">
                                <label for="checkout-recipient-email" class="block font-semibold text-ink-800">Email address <span class="text-ink-600 font-normal">(optional)</span></label>
                                <span class="text-xs text-ink-600">Order invoice &amp; tracking sent here</span>
                            </div>
                            <input id="checkout-recipient-email" type="email" autocomplete="email" placeholder="e.g. buyer@example.com" wire:model="recipientEmail" class="{{ $fieldClass }}"/>
                            @error('recipientEmail') <span class="{{ $errorClass }}">{{ $message }}</span> @enderror
                        </div>

                        <div class="sm:col-span-2">
                            <label for="checkout-street" class="block font-semibold text-ink-800 mb-1">Address (house, road, area) *</label>
                            <textarea id="checkout-street" rows="2" autocomplete="street-address" wire:model="streetAddress" class="w-full py-2.5 px-3 rounded-md border text-sm" @error('streetAddress') aria-invalid="true" @enderror></textarea>
                            @error('streetAddress') <span class="{{ $errorClass }}">{{ $message }}</span> @enderror
                        </div>

                        <div>
                            <label for="checkout-district" class="block font-semibold text-ink-800 mb-1">District *</label>
                            <div class="relative">
                                <select id="checkout-district" wire:model.live="city" class="appearance-none {{ $fieldClass }} pr-10 bg-white cursor-pointer">
                                    <option value="">Choose your district</option>
                                    @if ($city !== '' && ! in_array($city, $districts, true))
                                        <option value="{{ $city }}">{{ $city }}</option>
                                    @endif
                                    @foreach ($districts as $district)
                                        <option value="{{ $district }}">{{ $district }}</option>
                                    @endforeach
                                </select>
                                <svg class="absolute right-3 top-1/2 -translate-y-1/2 w-4 h-4 text-ink-600 pointer-events-none" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M19 9l-7 7-7-7"/></svg>
                            </div>
                            @error('city') <span class="{{ $errorClass }}">{{ $message }}</span> @enderror
                        </div>

                        <div>
                            <label for="checkout-postal-code" class="block font-semibold text-ink-800 mb-1">Postal code (optional)</label>
                            <input id="checkout-postal-code" type="text" inputmode="numeric" autocomplete="postal-code" wire:model="postalCode" class="{{ $fieldClass }} tabular-nums"/>
                            @error('postalCode') <span class="{{ $errorClass }}">{{ $message }}</span> @enderror
                        </div>

                        <fieldset class="sm:col-span-2 space-y-2 pt-1">
                            <legend class="font-semibold text-ink-800 mb-2">Delivery area *</legend>
                            <div class="grid grid-cols-1 sm:grid-cols-3 gap-2.5">
                                @foreach ($zoneQuotes as $zone => $zoneShipping)
                                    <label class="relative flex items-start justify-between gap-2 p-3.5 rounded-md cursor-pointer transition {{ $deliveryZone === $zone ? 'ring-2 ring-ink-950 bg-white' : 'ring-1 ring-ink-200 bg-white hover:ring-ink-500' }}">
                                        <span class="flex items-start gap-2.5">
                                            <input type="radio" wire:model.live="deliveryZone" value="{{ $zone }}" class="mt-0.5 w-4 h-4"/>
                                            <span>
                                                <span class="block font-bold text-ink-950">{{ \App\Services\Logistics\ShippingCalculatorService::ZONE_LABELS[$zone] }}</span>
                                                <span class="block text-xs text-ink-600">Delivery in {{ $storeConfig->getDeliverySla($zone) }}</span>
                                            </span>
                                        </span>
                                        <span class="font-bold tabular-nums shrink-0 {{ $zoneShipping <= 0 ? 'text-emerald-800' : 'text-ink-950' }}">
                                            {{ $zoneShipping <= 0 ? 'Free' : '৳'.number_format($zoneShipping, 0) }}
                                        </span>
                                    </label>
                                @endforeach
                            </div>
                            @error('deliveryZone') <span class="{{ $errorClass }}">{{ $message }}</span> @enderror
                        </fieldset>

                        @auth
                            <div class="sm:col-span-2 pt-4 border-t border-ink-100 space-y-2">
                                <label class="flex items-center gap-2.5 min-h-10 cursor-pointer text-sm font-semibold text-ink-900">
                                    <input type="checkbox" wire:model.live="saveToAddressBook" class="w-4 h-4 rounded">
                                    <span>Save this address for next time</span>
                                </label>
                                @if ($saveToAddressBook)
                                    <div class="pl-7">
                                        <label for="checkout-address-title" class="sr-only">Name this address</label>
                                        <input id="checkout-address-title" type="text" wire:model="newAddressTitle" placeholder="Name this address, e.g. Home or Shop" class="{{ $fieldClass }}"/>
                                    </div>
                                @endif
                            </div>
                        @endauth
                    </div>
                </div>
            </section>

            <!-- Step 2: payment -->
            <section class="rounded-lg bg-white ring-1 ring-ink-200" aria-labelledby="checkout-step-payment">
                <div class="px-5 sm:px-6 py-4 border-b border-ink-200">
                    <h2 id="checkout-step-payment" class="flex items-center gap-3 text-base font-extrabold text-ink-950" style="font-stretch: 110%">
                        <span class="grid place-items-center w-7 h-7 rounded-full bg-ink-950 text-white text-[0.8125rem] font-bold tabular-nums">2</span>
                        Payment
                    </h2>
                </div>

                <div class="p-5 sm:p-6 space-y-4">
                    <fieldset class="space-y-2.5">
                        <legend class="sr-only">Payment method</legend>
                        @foreach ($paymentMethods as $pm)
                            <label class="flex items-start gap-3 p-4 rounded-md cursor-pointer transition {{ $selectedPaymentMethodId === $pm->id ? 'ring-2 ring-ink-950 bg-white' : 'ring-1 ring-ink-200 bg-white hover:ring-ink-500' }}">
                                <input type="radio" name="payment_method" wire:model.live="selectedPaymentMethodId" value="{{ $pm->id }}" class="mt-0.5 w-4 h-4"/>
                                <span>
                                    <span class="block text-sm font-bold text-ink-950">{{ ['cod' => 'Cash on Delivery', 'bkash' => 'bKash', 'nagad' => 'Nagad'][$pm->slug] ?? $pm->name }}</span>
                                    <span class="block mt-0.5 text-[0.8125rem] text-ink-600">
                                        @if ($pm->slug === 'cod')
                                            Pay the delivery person in cash when your parcel arrives.
                                        @elseif (in_array($pm->slug, ['bkash', 'nagad'], true))
                                            Send money first, then enter the transaction ID.
                                        @else
                                            Test payment (only on the development site).
                                        @endif
                                    </span>
                                </span>
                            </label>
                        @endforeach
                    </fieldset>

                    {{-- Mobile wallet payment details --}}
                    @if ($selectedMethod && in_array($selectedMethod->slug, ['bkash', 'nagad']))
                        @php $walletName = $selectedMethod->slug === 'bkash' ? 'bKash' : 'Nagad'; @endphp
                        <div class="p-4 sm:p-5 rounded-md bg-ink-50 ring-1 ring-ink-200 space-y-3 text-sm">
                            <p class="font-bold text-ink-950">How to pay with {{ $walletName }}</p>
                            <ol class="list-decimal pl-5 space-y-1.5 text-ink-700 leading-relaxed">
                                <li>Send <strong class="text-ink-950 tabular-nums">৳{{ number_format($grandTotal, 2) }}</strong> to our {{ $walletName }} number <span class="serial font-bold text-ink-950 bg-white px-2 py-0.5 rounded ring-1 ring-ink-200">{{ $receivingNumber }}</span> using "Send Money".</li>
                                <li>Enter the number you paid from and the transaction ID from your {{ $walletName }} message.</li>
                            </ol>
                            <p class="text-[0.8125rem] text-ink-600">We check your payment before the seller sends your order.</p>
                            <div class="grid grid-cols-1 sm:grid-cols-2 gap-3 pt-1">
                                <div>
                                    <label for="checkout-mfs-number" class="block font-semibold text-ink-800 mb-1">Number you paid from *</label>
                                    <input id="checkout-mfs-number" type="tel" inputmode="numeric" wire:model="mfsSenderNumber" placeholder="01XXXXXXXXX" class="{{ $fieldClass }} bg-white tabular-nums"/>
                                    @error('mfsSenderNumber') <span class="{{ $errorClass }}">{{ $message }}</span> @enderror
                                </div>
                                <div>
                                    <label for="checkout-mfs-trx" class="block font-semibold text-ink-800 mb-1">Transaction ID *</label>
                                    <input id="checkout-mfs-trx" type="text" wire:model="mfsTransactionId" placeholder="e.g. 9J82KD8X" autocomplete="off" class="{{ $fieldClass }} bg-white uppercase"/>
                                    @error('mfsTransactionId') <span class="{{ $errorClass }}">{{ $message }}</span> @enderror
                                </div>
                            </div>
                        </div>
                    @endif
                </div>
            </section>
        </div>

        <!-- Order summary -->
        <aside class="lg:col-span-5 lg:sticky lg:top-36" aria-label="Your order">
            <div class="rounded-lg bg-white ring-1 ring-ink-200">
                <div class="px-5 sm:px-6 py-4 border-b border-ink-200 flex items-baseline justify-between gap-3">
                    <h2 class="text-base font-extrabold text-ink-950" style="font-stretch: 110%">Your order</h2>
                    <span class="text-[0.8125rem] text-ink-600 tabular-nums">{{ count($items) }} {{ str('line')->plural(count($items)) }}</span>
                </div>

                <div class="p-5 sm:p-6 space-y-5">
                    <ul class="divide-y divide-ink-100 max-h-80 overflow-y-auto -mr-2 pr-2">
                        @foreach ($items as $item)
                            <li class="py-2.5 first:pt-0 flex items-start justify-between gap-3 text-sm">
                                <div class="min-w-0">
                                    <p class="font-semibold text-ink-950 line-clamp-2">{{ $item['product_title'] }}</p>
                                    <p class="mt-0.5 text-[0.8125rem] text-ink-600 tabular-nums">Qty {{ $item['quantity'] }} × ৳{{ number_format($item['unit_price'], 2) }}</p>
                                    <p class="lot-line">Sold by {{ $item['seller_name'] }}</p>
                                </div>
                                <p class="font-bold text-ink-950 tabular-nums shrink-0">৳{{ number_format($item['unit_price'] * $item['quantity'], 2) }}</p>
                            </li>
                        @endforeach
                    </ul>

                    <!-- Coupon -->
                    <div class="pt-4 border-t border-ink-200 space-y-2">
                        <div class="flex items-center justify-between text-sm font-bold text-ink-950">
                            <label for="checkout-coupon">Coupon</label>
                            @if ($appliedCoupon)
                                <button type="button" wire:click="removeCheckoutCoupon" class="text-[0.8125rem] font-semibold text-ink-700 underline underline-offset-4 hover:text-deal-700 cursor-pointer">Remove</button>
                            @endif
                        </div>

                        @if ($appliedCoupon)
                            <div class="flex items-center justify-between p-3 rounded-md bg-emerald-50 ring-1 ring-emerald-200 text-emerald-900 text-sm">
                                <span class="serial font-bold uppercase">{{ $appliedCoupon['code'] }}</span>
                                <span class="font-bold tabular-nums">-৳{{ number_format($discountAmount, 2) }}</span>
                            </div>
                        @else
                            <div class="flex gap-2">
                                <input id="checkout-coupon" type="text" wire:model="checkoutCouponCode" placeholder="Coupon code" autocomplete="off" class="flex-1 min-w-0 {{ $fieldClass }} uppercase"/>
                                <button type="button" wire:click="applyCheckoutCoupon" wire:loading.attr="disabled" wire:target="applyCheckoutCoupon" class="btn btn-ink">Apply</button>
                            </div>
                        @endif

                        @if ($couponMessage)
                            <p class="text-[0.8125rem] font-semibold text-emerald-800" role="status">{{ $couponMessage }}</p>
                        @endif
                        @if ($couponError)
                            <p class="text-[0.8125rem] font-semibold text-deal-700" role="alert">{{ $couponError }}</p>
                        @endif
                    </div>

                    <!-- Totals -->
                    <dl class="pt-4 border-t border-ink-200 space-y-2 text-sm">
                        <div class="flex justify-between gap-3">
                            <dt class="text-ink-600">Items</dt>
                            <dd class="font-semibold text-ink-950 tabular-nums">৳{{ number_format($subtotal, 2) }}</dd>
                        </div>
                        @if ($discountAmount > 0)
                            <div class="flex justify-between gap-3 text-emerald-800">
                                <dt>Discount</dt>
                                <dd class="font-semibold tabular-nums">-৳{{ number_format($discountAmount, 2) }}</dd>
                            </div>
                        @endif
                        <div class="flex justify-between gap-3">
                            <dt class="text-ink-600"><span>Delivery</span></dt>
                            @if ($shippingFee == 0)
                                <dd class="font-bold text-emerald-800">Free</dd>
                            @else
                                <dd class="font-semibold text-ink-950 tabular-nums">৳{{ number_format($shippingFee, 2) }}</dd>
                            @endif
                        </div>
                        @if (count($shippingBreakdown['vendors'] ?? []) > 0)
                            <div class="pl-3 space-y-1 text-[0.8125rem]">
                                @foreach ($shippingBreakdown['vendors'] as $v)
                                    <div class="flex justify-between gap-3 text-ink-600">
                                        <dt class="truncate">{{ $v['store_name'] }}</dt>
                                        <dd class="shrink-0 tabular-nums {{ $v['is_free'] ? 'font-semibold text-emerald-800' : 'text-ink-800' }}">
                                            {{ $v['is_free'] ? 'Free (over ৳' . number_format($v['threshold']) . ')' : '৳' . number_format($v['shipping_fee'], 2) }}
                                        </dd>
                                    </div>
                                @endforeach
                            </div>
                        @endif
                        <div class="flex justify-between items-baseline gap-3 pt-3 border-t-2 border-ink-950">
                            <dt class="text-base font-bold text-ink-950">Total</dt>
                            <dd class="denomination text-[1.875rem] text-ink-950">৳{{ number_format($grandTotal, 2) }}</dd>
                        </div>
                    </dl>

                    @if ($awaitingPhoneCode)
                        <div class="p-4 rounded-md bg-brand-50 ring-1 ring-brand-200 space-y-3" wire:key="phone-code-step">
                            <p class="text-sm font-semibold text-brand-900" role="status">{{ $phoneCodeNotice }}</p>
                            <div>
                                <label for="phoneCode" class="block text-sm font-bold text-ink-900 mb-1">SMS code</label>
                                <input
                                    id="phoneCode"
                                    type="text"
                                    inputmode="numeric"
                                    autocomplete="one-time-code"
                                    maxlength="8"
                                    wire:model="phoneCode"
                                    class="w-full h-12 px-3 rounded-md border bg-white text-lg tracking-[0.3em] font-bold tabular-nums"
                                    placeholder="123456"
                                >
                                @error('phoneCode') <p class="{{ $errorClass }}">{{ $message }}</p> @enderror
                            </div>
                            <button type="button" wire:click="confirmPhoneCode" wire:loading.attr="disabled" wire:target="confirmPhoneCode" class="btn btn-lg btn-primary w-full">
                                <span wire:loading.remove wire:target="confirmPhoneCode">Confirm and place order</span>
                                <span wire:loading wire:target="confirmPhoneCode">Placing your order…</span>
                            </button>
                            <div class="flex justify-between gap-3 text-[0.8125rem]">
                                <button type="button" wire:click="resendPhoneCode" class="font-bold text-ink-900 underline underline-offset-4 cursor-pointer">Send a new code</button>
                                <button type="button" wire:click="changePhoneNumber" class="font-semibold text-ink-700 underline underline-offset-4 cursor-pointer">Change phone number</button>
                            </div>
                        </div>
                    @else
                        <button type="submit" wire:loading.attr="disabled" wire:target="placeOrder" class="btn btn-lg btn-primary w-full">
                            <span wire:loading wire:target="placeOrder" class="w-4 h-4 rounded-full border-2 border-white/40 border-t-white animate-spin" aria-hidden="true"></span>
                            <span wire:loading.remove wire:target="placeOrder">Place order</span>
                            <span wire:loading wire:target="placeOrder">Placing your order…</span>
                        </button>
                        @guest
                            <p class="text-[0.8125rem] text-ink-600 text-center">We will text a code to your phone to confirm the order.</p>
                        @endguest
                    @endif

                    <p class="flex items-start gap-2 pt-1 text-[0.8125rem] text-ink-600">
                        <svg class="w-4 h-4 mt-px shrink-0 text-brand-700" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M12 3l7 3v5c0 4.5-3 8.3-7 10-4-1.7-7-5.5-7-10V6l7-3z"/></svg>
                        Your payment is held until your order is delivered.
                    </p>
                </div>
            </div>
        </aside>
    </form>
    @endif
</div>

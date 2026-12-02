<div class="max-w-4xl mx-auto px-4 sm:px-6 lg:px-8 py-12">
    @if ($isSubmitted)
        <div class="bg-white rounded-lg border border-ink-200 p-8 sm:p-12 text-center space-y-6">
            <div class="w-20 h-20 bg-emerald-100 text-emerald-600 rounded-full flex items-center justify-center mx-auto">
                <svg class="w-10 h-10" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"/>
                </svg>
            </div>

            <div class="space-y-2">
                <h2 class="text-2xl sm:text-3xl font-extrabold text-ink-900">Application Submitted Successfully!</h2>
                <p class="text-sm text-ink-600 max-w-lg mx-auto leading-relaxed">
                    Thank you for applying to sell on <strong class="text-brand-700">B2B Haat</strong>. Your factory / merchant profile for <strong class="text-ink-900">{{ $storeName }}</strong> has been queued for Super Admin KYC verification.
                </p>
            </div>

            <div class="p-6 bg-ink-50 rounded-lg border border-ink-200 text-xs text-left max-w-md mx-auto space-y-2 text-ink-600">
                <div class="font-bold text-ink-900 text-[11px] mb-2">Next Steps for Onboarding:</div>
                <div class="flex items-start gap-2">
                    <span class="text-brand-700 font-bold">1.</span>
                    <span>Admin reviews your trade license & TIN details within 24 business hours.</span>
                </div>
                <div class="flex items-start gap-2">
                    <span class="text-brand-700 font-bold">2.</span>
                    <span>Once approved, log into your dedicated vendor workspace at <code class="tabular-nums bg-ink-200 px-1 rounded">/seller/login</code>.</span>
                </div>
                <div class="flex items-start gap-2">
                    <span class="text-brand-700 font-bold">3.</span>
                    <span>Start listing dual-channel products in Bangladeshi Taka (৳) and fulfilling sub-orders with courier integration.</span>
                </div>
            </div>

            <div class="pt-4">
                <a href="{{ route('catalog.index') }}" class="inline-block py-3 px-6 rounded-xl bg-brand-800 hover:bg-brand-700 text-white font-bold text-xs transition">
                    Return to Marketplace
                </a>
            </div>
        </div>
    @else
        <div class="space-y-8">
            <!-- Header -->
            <div class="text-center space-y-3 max-w-2xl mx-auto">
                <span class="inline-flex items-center gap-1.5 px-3 py-1 rounded-full text-xs font-bold bg-emerald-100 text-emerald-800 border border-emerald-200">
                    Merchant & Factory Onboarding
                </span>
                <h1 class="text-3xl sm:text-4xl font-extrabold text-ink-900 tracking-tight">Open Your Factory Store on B2B Haat</h1>
                <p class="text-sm text-ink-600 leading-relaxed">
                    Liquidate wholesale bulk lots to verified shopkeepers across all 64 districts while earning premium margins on single-unit retail sales.
                </p>
            </div>

            <!-- Perks Grid -->
            <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
                <div class="p-5 rounded-lg bg-white border border-ink-200 space-y-2">
                    <div class="w-8 h-8 rounded-lg bg-brand-50 text-brand-700 flex items-center justify-center font-bold text-sm">৳</div>
                    <h3 class="font-bold text-ink-900 text-sm">Dual Sourcing Channels</h3>
                    <p class="text-xs text-ink-500 leading-relaxed">Offer bulk MOQ tiers (e.g. 50+ pcs) to boutiques and retail rates to consumers from one listing.</p>
                </div>
                <div class="p-5 rounded-lg bg-white border border-ink-200 space-y-2">
                    <div class="w-8 h-8 rounded-lg bg-emerald-50 text-emerald-600 flex items-center justify-center"><x-storefront.icon name="shield" class="w-4 h-4" /></div>
                    <h3 class="font-bold text-ink-900 text-sm">48-Hour Escrow Protection</h3>
                    <p class="text-xs text-ink-500 leading-relaxed">Customer payments are locked in escrow and released automatically 48h after delivery handover.</p>
                </div>
                <div class="p-5 rounded-lg bg-white border border-ink-200 space-y-2">
                    <div class="w-8 h-8 rounded-lg bg-blue-50 text-blue-600 flex items-center justify-center"><x-storefront.icon name="truck" class="w-4 h-4" /></div>
                    <h3 class="font-bold text-ink-900 text-sm">Courier Integration</h3>
                    <p class="text-xs text-ink-500 leading-relaxed">1-click consignment creation with Steadfast, Pathao, RedX, and Paperfly with automated milestone logs.</p>
                </div>
            </div>

            @if ($errorMessage)
                <div class="p-4 rounded-xl bg-deal-50 border border-deal-200 text-deal-800 text-xs font-semibold flex items-center gap-2">
                    <svg class="w-5 h-5 text-deal-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4m0 4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/>
                    </svg>
                    <span>{{ $errorMessage }}</span>
                </div>
            @endif

            <!-- Registration Form -->
            <form wire:submit="registerStore" class="bg-white rounded-lg border border-ink-200 p-6 sm:p-10 space-y-6">
                <div class="border-b border-ink-100 pb-4">
                    <h2 class="text-base font-bold text-ink-900">1. Store & Business Profile</h2>
                    <p class="text-xs text-ink-500 mt-0.5">Enter your shop, factory, or company details as registered.</p>
                </div>

                <div class="grid grid-cols-1 sm:grid-cols-2 gap-4 text-xs">
                    <div>
                        <label class="block font-semibold text-ink-700 mb-1">Store / Factory Name *</label>
                        <input 
                            type="text" 
                            wire:model="storeName" 
                            placeholder="e.g. Dhaka Garments Direct Ltd" 
                            class="w-full py-2.5 px-3 border border-ink-300 rounded-xl focus:ring-2 focus:ring-brand-700"
                        />
                        @error('storeName') <span class="text-deal-600 text-[11px]">{{ $message }}</span> @enderror
                    </div>

                    <div>
                        <label class="block font-semibold text-ink-700 mb-1">Owner / Authorized Representative *</label>
                        <input 
                            type="text" 
                            wire:model="ownerName" 
                            placeholder="e.g. Shahidul Alam" 
                            class="w-full py-2.5 px-3 border border-ink-300 rounded-xl focus:ring-2 focus:ring-brand-700"
                        />
                        @error('ownerName') <span class="text-deal-600 text-[11px]">{{ $message }}</span> @enderror
                    </div>

                    <div>
                        <label class="block font-semibold text-ink-700 mb-1">Trade License Number (Optional / Recommended)</label>
                        <input 
                            type="text" 
                            wire:model="tradeLicense" 
                            placeholder="e.g. TRAD/DNCC/2026/XXXXX" 
                            class="w-full py-2.5 px-3 border border-ink-300 rounded-xl focus:ring-2 focus:ring-brand-700 tabular-nums"
                        />
                    </div>

                    <div>
                        <label class="block font-semibold text-ink-700 mb-1">Tax Identification Number (TIN)</label>
                        <input 
                            type="text" 
                            wire:model="tinNumber" 
                            placeholder="e.g. TIN-XXXXXXXXXX" 
                            class="w-full py-2.5 px-3 border border-ink-300 rounded-xl focus:ring-2 focus:ring-brand-700 tabular-nums"
                        />
                    </div>

                    <div>
                        <label class="block font-semibold text-ink-700 mb-1">District / Hub City *</label>
                        <input 
                            type="text" 
                            wire:model="city" 
                            placeholder="e.g. Dhaka / Chittagong / Narayanganj" 
                            class="w-full py-2.5 px-3 border border-ink-300 rounded-xl focus:ring-2 focus:ring-brand-700"
                        />
                    </div>

                    <div>
                        <label class="block font-semibold text-ink-700 mb-1">Factory / Warehouse Address</label>
                        <input 
                            type="text" 
                            wire:model="businessAddress" 
                            placeholder="e.g. Plot 12, Tongi Industrial Area" 
                            class="w-full py-2.5 px-3 border border-ink-300 rounded-xl focus:ring-2 focus:ring-brand-700"
                        />
                    </div>
                </div>

                <div class="border-b border-ink-100 pt-4 pb-4">
                    <h2 class="text-base font-bold text-ink-900">2. Login Credentials</h2>
                    <p class="text-xs text-ink-500 mt-0.5">You will use this email and password to log into `/seller`.</p>
                </div>

                <div class="grid grid-cols-1 sm:grid-cols-3 gap-4 text-xs">
                    <div>
                        <label class="block font-semibold text-ink-700 mb-1">Email Address *</label>
                        <input 
                            type="email" 
                            wire:model="email" 
                            placeholder="vendor@company.com" 
                            class="w-full py-2.5 px-3 border border-ink-300 rounded-xl focus:ring-2 focus:ring-brand-700"
                        />
                        @error('email') <span class="text-deal-600 text-[11px]">{{ $message }}</span> @enderror
                    </div>

                    <div>
                        <label class="block font-semibold text-ink-700 mb-1">Contact Mobile Number *</label>
                        <input 
                            type="text" 
                            wire:model="phone" 
                            placeholder="+88017XXXXXXXX" 
                            class="w-full py-2.5 px-3 border border-ink-300 rounded-xl focus:ring-2 focus:ring-brand-700"
                        />
                        @error('phone') <span class="text-deal-600 text-[11px]">{{ $message }}</span> @enderror
                    </div>

                    <div>
                        <label class="block font-semibold text-ink-700 mb-1">Password (Min. 8 chars) *</label>
                        <input 
                            type="password" 
                            wire:model="password" 
                            placeholder="••••••••" 
                            class="w-full py-2.5 px-3 border border-ink-300 rounded-xl focus:ring-2 focus:ring-brand-700"
                        />
                        @error('password') <span class="text-deal-600 text-[11px]">{{ $message }}</span> @enderror
                    </div>
                </div>

                <div class="pt-4">
                    <button 
                        type="submit" 
                        class="w-full py-4 px-6 rounded-lg bg-brand-800 hover:bg-brand-700 text-white font-bold text-sm transition flex items-center justify-center gap-2 cursor-pointer"
                    >
                        <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z"/>
                        </svg>
                        Submit Merchant Application & Open Store
                    </button>
                </div>
            </form>
        </div>
    @endif
</div>

<div class="max-w-5xl mx-auto px-4 sm:px-6 lg:px-8 py-10 space-y-8">
    <div class="text-center space-y-2 max-w-xl mx-auto">
        <h1 class="text-3xl font-extrabold text-ink-900 tracking-tight">Track your order</h1>
        <p class="text-xs text-ink-500 leading-relaxed">
            Enter your order number to see where each parcel is.
        </p>
    </div>

    <!-- Search Form -->
    <div class="p-6 rounded-lg bg-white border border-ink-200 max-w-2xl mx-auto">
        <form wire:submit="searchOrder" class="grid grid-cols-1 sm:grid-cols-12 gap-3">
            <div class="sm:col-span-6">
                <label class="block text-xs font-semibold text-ink-700 mb-1">Order number or courier tracking number *</label>
                <input 
                    type="text" 
                    wire:model="orderNumber" 
                    placeholder="e.g. ORD-XXXXXX" 
                    class="w-full py-2 px-3 border border-ink-300 rounded-xl text-xs tabular-nums uppercase focus:ring-2 focus:ring-brand-700"
                />
            </div>

            <div class="sm:col-span-4">
                <label class="block text-xs font-semibold text-ink-700 mb-1">Mobile number used for the order</label>
                <input 
                    type="text" 
                    wire:model="phone" 
                    placeholder="e.g. 01712345678" 
                    class="w-full py-2 px-3 border border-ink-300 rounded-xl text-xs focus:ring-2 focus:ring-brand-700"
                />
            </div>

            <div class="sm:col-span-2 flex items-end">
                <button 
                    type="submit" 
                    class="w-full py-2 px-3 rounded-xl bg-brand-800 hover:bg-brand-700 text-white font-bold text-xs transition cursor-pointer"
                >
                    Track
                </button>
            </div>
        </form>

        @if ($searchError)
            <div class="mt-4 p-3 rounded-xl bg-deal-50 border border-deal-200 text-deal-700 text-xs font-medium">
                {{ $searchError }}
            </div>
        @endif
    </div>

    <!-- Order & Sub-Orders Display -->
    @if ($order)
        <div class="space-y-6">
            @if ($actionFeedback)
                <div class="p-4 rounded-lg bg-emerald-50 border border-emerald-200 text-emerald-800 text-xs flex items-center gap-2">
                    <svg class="w-4 h-4 text-emerald-600 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"/></svg>
                    <span>{{ $actionFeedback }}</span>
                </div>
            @endif

            @if ($actionError)
                <div class="p-4 rounded-lg bg-deal-50 border border-deal-200 text-deal-800 text-xs flex items-center gap-2">
                    <svg class="w-4 h-4 text-deal-600 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4m0 4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
                    <span>{{ $actionError }}</span>
                </div>
            @endif

            <!-- Master Order Summary Card -->
            <div class="p-6 rounded-lg bg-white border border-ink-200 space-y-4">
                <div class="flex flex-wrap items-baseline justify-between gap-4 border-b border-ink-100 pb-4">
                    <div>
                        <span class="text-xs text-ink-400 tabular-nums">Order</span>
                        <div class="text-xl font-extrabold text-ink-900 tabular-nums">{{ $order->order_number }}</div>
                    </div>

                    <div class="flex items-center gap-3">
                        <a 
                            href="{{ route('order.invoice', $order->order_number) }}" 
                            target="_blank"
                            class="px-3 py-1 rounded-lg border border-ink-300 hover:border-ink-400 bg-white text-xs font-bold text-ink-700 flex items-center gap-1 transition"
                        >
                            <svg class="w-3.5 h-3.5 text-brand-700" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 17h2a2 2 0 002-2v-4a2 2 0 00-2-2H5a2 2 0 00-2 2v4a2 2 0 002 2h2m2 4h6a2 2 0 002-2v-4a2 2 0 00-2-2H9a2 2 0 00-2 2v4a2 2 0 002 2zm8-12V5a2 2 0 00-2-2H9a2 2 0 00-2 2v4h10z"/>
                            </svg>
                            Print invoice
                        </a>

                        @php
                            $canCancelOrder = $order->orderStatus?->slug !== 'cancelled' && 
                                $order->subOrders->every(fn($s) => $s->fulfillmentStatus?->slug === 'unfulfilled');
                        @endphp

                        @if ($canCancelOrder)
                            <button 
                                type="button" 
                                wire:click="cancelEntireOrder"
                                wire:confirm="Cancel this whole order? This can't be undone."
                                class="px-3 py-1 rounded-lg border border-deal-200 hover:border-deal-200 bg-deal-50 hover:bg-deal-100 text-deal-700 text-xs font-bold transition cursor-pointer"
                            >
                                Cancel order
                            </button>
                        @endif

                        <span class="px-2.5 py-1 rounded-full text-xs font-bold" style="background-color: {{ $order->orderStatus?->badge_color }}20; color: {{ $order->orderStatus?->badge_color }};">
                            {{ $order->orderStatus?->name }}
                        </span>
                        <span class="px-2.5 py-1 rounded-full text-xs font-bold" style="background-color: {{ $order->paymentStatus?->badge_color }}20; color: {{ $order->paymentStatus?->badge_color }};">
                            Payment: {{ $order->paymentStatus?->name }}
                        </span>
                    </div>
                </div>

                <div class="grid grid-cols-2 sm:grid-cols-4 gap-4 text-xs text-ink-600">
                    <div>
                        <span class="text-ink-400 block">Placed on</span>
                        <strong class="text-ink-800">{{ $order->created_at->format('d M Y, g:i A') }}</strong>
                    </div>
                    <div>
                        <span class="text-ink-400 block">Payment</span>
                        <strong class="text-ink-800">{{ $order->paymentMethod?->name }}</strong>
                    </div>
                    <div>
                        <span class="text-ink-400 block">Delivery</span>
                        <strong class="text-ink-800">{{ $order->shipping_amount == 0 ? 'Free' : '৳' . number_format($order->shipping_amount, 2) }}</strong>
                    </div>
                    <div>
                        <span class="text-ink-400 block">Total</span>
                        <strong class="text-ink-900 text-sm">৳{{ number_format($order->total_amount, 2) }}</strong>
                        @if ($order->discount_amount > 0)
                            <span class="block text-[11px] text-emerald-600 font-semibold tabular-nums">(Saved ৳{{ number_format($order->discount_amount, 2) }})</span>
                        @endif
                    </div>
                </div>
            </div>

            <!-- Sub-Orders / Packages Breakdown -->
            <div class="space-y-4">
                <h3 class="text-sm font-bold text-ink-500">
                    {{ $order->subOrders->count() === 1 ? '1 parcel' : $order->subOrders->count().' parcels' }}
                </h3>

                @foreach ($order->subOrders as $subOrder)
                    <div class="p-6 rounded-lg bg-white border border-ink-200 space-y-5">
                        <div class="flex flex-wrap items-baseline justify-between gap-2 border-b border-ink-100 pb-3">
                            <div>
                                <span class="text-[10px] tabular-nums text-ink-400">Parcel</span>
                                <h4 class="text-base font-extrabold text-ink-900 tabular-nums">{{ $subOrder->sub_order_number }}</h4>
                                <div class="text-xs text-ink-600 mt-0.5">
                                    Sent by <strong class="text-brand-700">{{ $subOrder->seller?->sellerProfile?->store_name }}</strong>
                                </div>
                            </div>

                            <div class="text-right space-y-1">
                                <span class="px-2.5 py-0.5 rounded-full text-xs font-bold" style="background-color: {{ $subOrder->fulfillmentStatus?->badge_color }}20; color: {{ $subOrder->fulfillmentStatus?->badge_color }};">
                                    {{ $subOrder->fulfillmentStatus?->name }}
                                </span>
                                @if ($subOrder->tracking_number)
                                    <div class="text-xs tabular-nums text-ink-700">
                                        {{ $subOrder->courier_name ?? 'Courier' }}: 
                                        @if ($subOrder->tracking_url)
                                            <a href="{{ $subOrder->tracking_url }}" target="_blank" rel="noopener noreferrer" class="text-brand-700 hover:text-brand-800 underline font-bold inline-flex items-center gap-1" title="Open live courier tracking page">
                                                <span>{{ $subOrder->tracking_number }}</span>
                                                <svg class="w-3 h-3" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 6H6a2 2 0 00-2 2v10a2 2 0 002 2h10a2 2 0 002-2v-4M14 4h6m0 0v6m0-6L10 14"/></svg>
                                            </a>
                                        @else
                                            <strong>{{ $subOrder->tracking_number }}</strong>
                                        @endif
                                    </div>
                                @endif
                            </div>
                        </div>

                        <!-- Self-Delivery Handover Code Banner (Decision D5) -->
                        @if ($subOrder->is_self_delivered)
                            <div class="p-4 rounded-xl border {{ $subOrder->fulfillmentStatus?->slug === 'delivered' ? 'bg-emerald-50 border-emerald-200 text-emerald-900' : 'bg-amber-50 border-amber-300 text-amber-950' }}">
                                <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3">
                                    <div class="space-y-0.5">
                                        <div class="flex items-center gap-2">
                                            <h5 class="font-bold text-sm">
                                                {{ $subOrder->fulfillmentStatus?->slug === 'delivered' ? 'Delivered by the seller' : 'The seller delivers this parcel' }}
                                            </h5>
                                        </div>
                                        <p class="text-xs text-ink-600">
                                            @if ($subOrder->fulfillmentStatus?->slug === 'delivered')
                                                Received on {{ $subOrder->handover_confirmed_at?->format('d M Y, g:i A') ?? 'delivery' }}.
                                            @else
                                                Check your parcel first, then give this 6-digit code to the delivery person. Don't share it before you have the parcel.
                                            @endif
                                        </p>
                                    </div>
                                    @if ($canSeeHandoverCode && $subOrder->handover_code && $subOrder->fulfillmentStatus?->slug !== 'delivered')
                                        <div class="text-center sm:text-right shrink-0">
                                            <span class="text-xs font-bold text-ink-600 block">Your delivery code</span>
                                            <div class="inline-block px-4 py-1.5 rounded-lg bg-amber-200/80 border border-amber-400 tabular-nums font-extrabold text-xl text-amber-950 shadow-inner select-all">{{ $subOrder->handover_code }}</div>
                                        </div>
                                    @endif
                                </div>
                                @if ($canSeeHandoverCode && $subOrder->isOpenSelfDelivery())
                                    <div class="mt-3 pt-3 border-t border-amber-300/70">
                                        @if ($subOrder->delivery_request_type === \App\Models\SubOrder::REQUEST_BUYER_NOT_RECEIVED && $subOrder->hasWaitingDeliveryRequest())
                                            <p class="text-xs text-amber-900 mb-2">You told us you didn't get this parcel. B2Bhaat is checking it. If it has arrived since, tap "I received it".</p>
                                        @elseif ($subOrder->delivery_request_type === \App\Models\SubOrder::REQUEST_SELLER_BUYER_REFUSED && $subOrder->hasWaitingDeliveryRequest())
                                            <p class="text-xs text-amber-900 mb-2">The seller says you refused this parcel. If you did receive it, tap "I received it".</p>
                                        @else
                                            <p class="text-xs text-amber-900 mb-2">Got the parcel but didn't give the code? Tell us here.</p>
                                        @endif
                                        <div class="flex flex-wrap gap-2">
                                            <button type="button" wire:click="confirmSelfDeliveryReceived({{ $subOrder->id }})" wire:confirm="Confirm you received parcel #{{ $subOrder->sub_order_number }}?" wire:loading.attr="disabled"
                                                class="px-3 py-1.5 rounded-lg bg-emerald-600 hover:bg-emerald-700 text-white text-xs font-bold">I received it</button>
                                            @unless ($subOrder->hasWaitingDeliveryRequest())
                                                <button type="button" wire:click="reportSelfDeliveryNotReceived({{ $subOrder->id }})" wire:confirm="Tell B2Bhaat you did not get parcel #{{ $subOrder->sub_order_number }}?" wire:loading.attr="disabled"
                                                    class="px-3 py-1.5 rounded-lg bg-white hover:bg-amber-100 border border-amber-400 text-amber-950 text-xs font-bold">I didn't get it</button>
                                            @endunless
                                        </div>
                                    </div>
                                @endif
                            </div>
                        @endif

                        <!-- Items in Package -->
                        <div class="space-y-1.5 text-xs">
                            <span class="text-ink-600 font-semibold text-xs">Items</span>
                            <div class="divide-y divide-ink-100 bg-ink-50 rounded-xl p-3 border border-ink-100">
                                @foreach ($subOrder->items as $item)
                                    <div class="py-1.5 flex justify-between items-center">
                                        <div>
                                            <span class="font-semibold text-ink-800">{{ $item->product?->title }}</span>
                                            <span class="text-ink-500">× {{ $item->quantity }}</span>
                                        </div>
                                        <span class="tabular-nums font-bold text-ink-700">৳{{ number_format($item->total_price, 2) }}</span>
                                    </div>
                                @endforeach
                            </div>
                        </div>

                        {{-- 5.7: what the buyer is owed back for this parcel, and whether it has been paid --}}
                        @foreach ($subOrder->refunds as $refund)
                            @if ($refund->isPending())
                                <div class="rounded-xl border border-amber-200 bg-amber-50 px-3 py-2 text-[12px] text-amber-900">
                                    <span class="font-bold">Refund owed to you: ৳{{ number_format((float) $refund->amount, 2) }}.</span>
                                    B2Bhaat will send it back to the way you paid and update this page when it is done.
                                </div>
                            @else
                                <div class="rounded-xl border border-emerald-200 bg-emerald-50 px-3 py-2 text-[12px] text-emerald-900">
                                    <span class="font-bold">Refund paid: ৳{{ number_format((float) $refund->amount, 2) }}</span>
                                    @if ($refund->paid_at) on {{ $refund->paid_at->timezone(config('app.display_timezone'))->format('d M Y') }}@endif
                                    @if (filled($refund->method)) by {{ \App\Services\Orders\RefundService::METHODS[$refund->method] ?? $refund->method }}@endif
                                    @if (filled($refund->reference)) (ref. {{ $refund->reference }})@endif.
                                </div>
                            @endif
                        @endforeach

                        {{-- R4: a settled return whose refund changed because the kept units dropped a Mix & Match tier --}}
                        @foreach ($subOrder->returnRequests->where('status', \App\Models\ReturnRequest::STATUS_APPROVED) as $settledReturn)
                            @php $offerAdjustment = \App\Models\ReturnRequest::offerAdjustmentAmount($settledReturn->offerAdjustmentTotal()); @endphp
                            @if ($offerAdjustment !== null)
                                <div class="rounded-xl border border-ink-200 bg-ink-50 px-3 py-2 text-[12px] text-ink-700">
                                    <span class="font-bold">Bulk discount adjusted: {{ $offerAdjustment }}</span>
                                    on your return of {{ $settledReturn->itemsSummary() }}.
                                </div>
                            @endif
                        @endforeach

                        <!-- Package Action Controls (Cancel / Return Dispute) -->
                        <div class="flex items-center justify-between text-xs pt-1">
                            <div>
                                @if ($subOrder->fulfillmentStatus?->slug === 'delivered')
                                    @php
                                        $pendingReturn = $subOrder->returnRequests->firstWhere('status', 'pending');
                                        $escalatedReturn = $subOrder->returnRequests->firstWhere('status', \App\Models\ReturnRequest::STATUS_ESCALATED);
                                        $latestDecided = $subOrder->returnRequests->where('status', \App\Models\ReturnRequest::STATUS_REJECTED)->sortByDesc('resolved_at')->first();
                                    @endphp
                                    @if ($latestDecided && ! $pendingReturn && ! $escalatedReturn)
                                        <div class="mb-2 max-w-xl rounded-xl border border-deal-200 bg-deal-50 p-3 text-[12px] text-deal-800">
                                            @if ($latestDecided->escalation_decided_at)
                                                <p class="font-bold">B2Bhaat reviewed your return and kept the seller's decision.</p>
                                                @if (filled($latestDecided->admin_arbitration_note))<p class="mt-0.5">{{ $latestDecided->admin_arbitration_note }}</p>@endif
                                            @else
                                                <p class="font-bold">The seller did not accept your return.</p>
                                                @if (filled($latestDecided->seller_note))<p class="mt-0.5">Seller's reason: {{ $latestDecided->seller_note }}</p>@endif
                                                @if ($latestDecided->canBeEscalated())
                                                    @if ($escalatingReturnId === $latestDecided->id)
                                                        <div class="mt-2 space-y-2">
                                                            <label for="escalation-note" class="block font-semibold">Why is the seller's decision wrong?</label>
                                                            <textarea id="escalation-note" wire:model="escalationNote" rows="3" class="w-full rounded-lg border-deal-200 text-[12px] text-ink-900" placeholder="For example: the item was broken when it arrived, see my photos."></textarea>
                                                            @error('escalationNote')<p class="text-deal-700">{{ $message }}</p>@enderror
                                                            <div class="flex gap-2">
                                                                <button type="button" wire:click="submitEscalation" class="rounded-lg bg-deal-700 px-3 py-1.5 font-bold text-white hover:bg-deal-800">Send to B2Bhaat</button>
                                                                <button type="button" wire:click="cancelEscalation" class="rounded-lg border border-deal-200 bg-white px-3 py-1.5 font-bold text-deal-800">Cancel</button>
                                                            </div>
                                                        </div>
                                                    @else
                                                        <p class="mt-1">Think the seller is wrong? You can ask B2Bhaat to decide until {{ $latestDecided->escalationDeadline()?->timezone(config('app.display_timezone'))->format('d M, g:i A') }}.</p>
                                                        <button type="button" wire:click="openEscalation({{ $latestDecided->id }})" class="mt-2 rounded-lg border border-deal-200 bg-white px-3 py-1.5 font-bold text-deal-800 hover:bg-deal-100">Ask B2Bhaat to review</button>
                                                    @endif
                                                @endif
                                            @endif
                                        </div>
                                    @endif
                                    @if ($escalatedReturn)
                                        <span class="inline-flex items-center gap-1 px-2.5 py-1 rounded-lg bg-amber-50 border border-amber-200 text-amber-800 text-[11px] font-bold">
                                            B2Bhaat is reviewing your return. The seller is not paid until we decide.
                                        </span>
                                    @elseif ($pendingReturn)
                                        <span class="inline-flex items-center gap-1 px-2.5 py-1 rounded-lg bg-amber-50 border border-amber-200 text-amber-800 text-[11px] font-bold">
                                            Return request under review ({{ ucfirst($pendingReturn->requested_action) }})
                                        </span>
                                    @else
                                        <button 
                                            type="button" 
                                            wire:click="openReturnModal({{ $subOrder->id }})"
                                            class="inline-flex items-center gap-1 px-3 py-1.5 rounded-lg bg-brand-50 hover:bg-brand-100 border border-brand-200 text-brand-700 font-bold text-xs transition cursor-pointer"
                                        >
                                            <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M16 15v-1a4 4 0 00-4-4H8m0 0l3 3m-3-3l3-3m9 14V5a2 2 0 00-2-2H6a2 2 0 00-2 2v16l4-2 4 2 4-2 4 2z"/></svg>
                                            Report a problem
                                        </button>
                                    @endif
                                @elseif ($subOrder->fulfillmentStatus?->slug === 'unfulfilled')
                                    <button 
                                        type="button" 
                                        wire:click="cancelSubOrderConsignment({{ $subOrder->id }})"
                                        wire:confirm="Cancel this parcel? This can't be undone."
                                        class="px-2.5 py-1 rounded-lg border border-deal-200 hover:border-deal-200 bg-deal-50 hover:bg-deal-100 text-deal-700 font-bold text-[11px] transition cursor-pointer"
                                    >
                                        Cancel parcel
                                    </button>
                                    <span class="text-[11px] text-gray-500">You can cancel until the seller packs it.</span>
                                @elseif ($subOrder->fulfillmentStatus?->slug === 'processing')
                                    <span class="text-[11px] text-gray-500">Packed by the seller. To cancel, contact the seller or support.</span>
                                @elseif ($subOrder->fulfillmentStatus?->slug === 'cancelled' && filled($subOrder->cancel_reason))
                                    <span class="text-[11px] text-deal-700">
                                        Cancelled{{ match ($subOrder->cancelled_by) { 'seller' => ' by the seller', 'admin' => ' by B2Bhaat', default => '' } }}: {{ $subOrder->cancel_reason }}
                                    </span>
                                @endif
                            </div>
                        </div>

                        <!-- Courier Milestone Timeline -->
                        <div class="space-y-3 pt-2">
                            <h5 class="text-xs font-bold text-ink-800">Progress</h5>

                            @if ($subOrder->trackingLogs->isNotEmpty())
                                <ol class="relative border-l border-ink-200 ml-3 space-y-4">
                                    @foreach ($subOrder->trackingLogs as $log)
                                        <li class="mb-4 ml-4">
                                            <div class="absolute w-2.5 h-2.5 bg-brand-800 rounded-full mt-1 -left-1.25 border border-white"></div>
                                            <time class="mb-1 text-[11px] font-normal leading-none text-ink-400">
                                                {{ $log->logged_at ? $log->logged_at->format('d M Y, g:i A') : $log->created_at->format('d M Y, g:i A') }}
                                                @if ($log->hub_location) • Hub: {{ $log->hub_location }} @endif
                                            </time>
                                            <h6 class="text-xs font-bold text-ink-900">{{ $log->title }}</h6>
                                            @if ($log->description)
                                                <p class="text-xs text-ink-600 mt-0.5">{{ $log->description }}</p>
                                            @endif
                                        </li>
                                    @endforeach
                                </ol>
                            @else
                                <div class="p-3 rounded-xl bg-ink-50 border border-ink-100 text-xs text-ink-500 italic">
                                    The seller is preparing this parcel. Updates appear here once it is handed to the courier.
                                </div>
                            @endif
                        </div>
                    </div>
                @endforeach
            </div>
        </div>
    @endif

    <!-- Return / Dispute Request Modal -->
    @if ($showReturnModal)
        <div class="fixed inset-0 z-50 overflow-y-auto bg-ink-900/60 backdrop-blur-xs flex items-center justify-center p-4">
            <div class="bg-white rounded-lg max-w-lg w-full p-6 sm:p-8 space-y-6 shadow-2xl border border-ink-200 relative animate-in fade-in duration-200">
                <button 
                    wire:click="closeReturnModal" 
                    class="absolute top-5 right-5 text-ink-400 hover:text-ink-600 p-1 rounded-full hover:bg-ink-100 cursor-pointer"
                >
                    <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/></svg>
                </button>

                <div>
                    <span class="text-[10px] font-bold px-2 py-0.5 rounded bg-deal-100 text-deal-800">
                        Report a problem
                    </span>
                    <h2 class="text-xl font-extrabold text-ink-900 mt-1">Return or replace an item</h2>
                    <p class="text-xs text-ink-500 mt-0.5">
                        You can report a problem within {{ $returnWindowHours }} hours of delivery.
                    </p>
                </div>

                <form wire:submit="submitReturnRequest" class="space-y-4 text-xs">
                    <div>
                        <label class="block font-semibold text-ink-700 mb-1">What went wrong? *</label>
                        <select 
                            wire:model="returnReason" 
                            class="w-full py-2.5 px-3 border border-ink-300 rounded-xl focus:ring-2 focus:ring-brand-700 bg-white"
                        >
                            <option value="defective_item">The item doesn't work</option>
                            <option value="damaged_goods">It arrived damaged</option>
                            <option value="incorrect_variation">Wrong item, colour or size</option>
                            <option value="not_as_described">Not as described</option>
                            <option value="other">Something else</option>
                        </select>
                    </div>

                    @if (count($returnableItems) > 0)
                        <fieldset>
                            <legend class="block font-semibold text-ink-700 mb-1">Which items are you sending back? *</legend>
                            <p class="text-[11px] text-ink-500 mb-2">Set an item to 0 to keep it. The delivery charge is refunded only when the whole parcel comes back.</p>
                            <ul class="divide-y divide-ink-100 rounded-xl border border-ink-200">
                                @foreach ($returnableItems as $itemId => $line)
                                    <li wire:key="return-item-{{ $itemId }}" class="flex items-center justify-between gap-3 p-3">
                                        <label for="return-qty-{{ $itemId }}" class="min-w-0">
                                            <span class="block font-semibold text-ink-900 truncate">{{ $line['name'] }}</span>
                                            <span class="text-[11px] text-ink-500">{{ $line['remaining'] }} with you · {{ \App\Services\Formatting\Money::taka($line['unit_price']) }} each</span>
                                        </label>
                                        <input
                                            id="return-qty-{{ $itemId }}"
                                            type="number"
                                            min="0"
                                            max="{{ $line['remaining'] }}"
                                            inputmode="numeric"
                                            wire:model.live.debounce.400ms="returnQuantities.{{ $itemId }}"
                                            class="w-20 py-2 px-2 border border-ink-300 rounded-lg text-right focus:ring-2 focus:ring-brand-700"
                                        />
                                    </li>
                                @endforeach
                            </ul>
                            @error('returnQuantities.*') <span class="text-deal-600 text-[11px]">{{ $message }}</span> @enderror
                            @if ($returnRefundPreview !== null && $returnRefundPreview['adjustment'] > 0)
                                <div class="mt-2 rounded-xl border border-amber-200 bg-amber-50 p-3 text-[11px] text-amber-900 space-y-0.5">
                                    <p class="font-semibold">Bulk discount adjusted: −৳{{ number_format($returnRefundPreview['adjustment'], 2) }}</p>
                                    @if ($returnRefundPreview['refund'] <= 0)
                                        <p>Refund ৳0 — your bulk discount changed</p>
                                    @endif
                                </div>
                            @endif
                        </fieldset>
                    @endif

                    <div>
                        <label class="block font-semibold text-ink-700 mb-1">What would you like? *</label>
                        <div class="grid grid-cols-2 gap-3">
                            <label class="flex items-center gap-2 p-3 rounded-xl border border-ink-200 cursor-pointer hover:bg-ink-50 {{ $returnRequestedAction === 'refund' ? 'border-brand-800 bg-brand-50/50' : '' }}">
                                <input type="radio" value="refund" wire:model.live="returnRequestedAction" class="text-brand-700 focus:ring-brand-700"/>
                                <div>
                                    <strong class="block text-ink-900">Refund</strong>
                                    <span class="text-[10px] text-ink-500">Get your money back</span>
                                </div>
                            </label>

                            <label class="flex items-center gap-2 p-3 rounded-xl border border-ink-200 cursor-pointer hover:bg-ink-50 {{ $returnRequestedAction === 'replacement' ? 'border-brand-800 bg-brand-50/50' : '' }}">
                                <input type="radio" value="replacement" wire:model.live="returnRequestedAction" class="text-brand-700 focus:ring-brand-700"/>
                                <div>
                                    <strong class="block text-ink-900">Replacement</strong>
                                    <span class="text-[10px] text-ink-500">Get a new one</span>
                                </div>
                            </label>
                        </div>
                    </div>

                    <div>
                        <label class="block font-semibold text-ink-700 mb-1">Tell us more *</label>
                        <textarea 
                            rows="3" 
                            wire:model="returnDescription" 
                            placeholder="What is wrong with the item?"
                            class="w-full py-2 px-3 border border-ink-300 rounded-xl focus:ring-2 focus:ring-brand-700"
                        ></textarea>
                        @error('returnDescription') <span class="text-deal-600 text-[11px]">{{ $message }}</span> @enderror
                    </div>

                    @if ($actionError)
                        <p role="alert" class="rounded-xl border border-deal-200 bg-deal-50 p-3 text-deal-700">{{ $actionError }}</p>
                    @endif

                    <div class="pt-2 flex items-center justify-end gap-3">
                        <button 
                            type="button" 
                            wire:click="closeReturnModal" 
                            class="px-4 py-2 rounded-xl text-ink-600 hover:bg-ink-100 font-semibold cursor-pointer"
                        >
                            Cancel
                        </button>
                        <button 
                            type="submit" 
                            wire:loading.attr="disabled"
                            class="px-5 py-2.5 rounded-xl bg-deal-600 hover:bg-deal-700 text-white font-bold transition flex items-center gap-1.5 cursor-pointer"
                        >
                            <svg wire:loading class="animate-spin w-4 h-4 text-white" fill="none" viewBox="0 0 24 24"><circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle><path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8v8H4z"></path></svg>
                            <span>Send request</span>
                        </button>
                    </div>
                </form>
            </div>
        </div>
    @endif
</div>

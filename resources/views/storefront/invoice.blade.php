<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Commercial Tax Invoice - {{ $order->order_number }}</title>
    <x-brand.favicons />
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    <style>
        @media print {
            .no-print { display: none !important; }
            body { background: white !important; padding: 0 !important; }
            .invoice-box { border: none !important; box-shadow: none !important; }
        }
    </style>
</head>
<body class="bg-ink-100 text-ink-800 font-sans p-4 sm:p-8">
    <div class="max-w-4xl mx-auto space-y-4">
        <!-- Print / Back Toolbar -->
        <div class="no-print flex justify-between items-center bg-white p-4 rounded-lg border border-ink-200">
            <a href="{{ route('tracking.show', ['order' => $order->order_number]) }}" class="text-xs font-bold text-ink-600 hover:text-ink-900 flex items-center gap-1">Back to Order Tracking
            </a>
            <button onclick="window.print()" class="px-4 py-2 rounded-xl bg-brand-800 hover:bg-brand-700 text-white font-bold text-xs transition flex items-center gap-1.5 cursor-pointer">
                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 17h2a2 2 0 002-2v-4a2 2 0 00-2-2H5a2 2 0 00-2 2v4a2 2 0 002 2h2m2 4h6a2 2 0 002-2v-4a2 2 0 00-2-2H9a2 2 0 00-2 2v4a2 2 0 002 2zm8-12V5a2 2 0 00-2-2H9a2 2 0 00-2 2v4h10z"/>
                </svg>
                Print Official Invoice & Challan
            </button>
        </div>

        @php
            $storeConfig = app(\App\Services\Settings\StoreConfigurationService::class);
            $identity = $storeConfig->getStoreIdentity();
            $invoiceDisplay = $storeConfig->getInvoiceDisplaySettings();
        @endphp
        <!-- Invoice Printable Paper -->
        <div class="invoice-box bg-white p-8 sm:p-12 rounded-lg border border-ink-200 space-y-8">
            <!-- Header -->
            <div class="flex justify-between items-start border-b border-ink-200 pb-8">
                <div>
                    <div class="flex items-center gap-2">
                        <img src="{{ $identity['logo_url'] }}" alt="{{ $identity['name'] }} logo" width="44" height="44" class="w-11 h-11 object-contain">
                        <h1 class="text-2xl font-extrabold text-ink-900 tracking-tight">{{ $identity['name'] }}</h1>
                    </div>
                    @if ($identity['tagline'])
                        <p class="text-xs text-ink-500 mt-1">{{ $identity['tagline'] }}</p>
                    @endif
                    @if ($identity['address'])
                        <p class="text-[11px] text-ink-500 tabular-nums mt-0.5">{{ $identity['address'] }}</p>
                    @endif
                    @if ($identity['helpline'] || $identity['email'])
                        <p class="text-[11px] text-ink-400">{{ collect([$identity['helpline'] ? 'Helpline: '.$identity['helpline'] : null, $identity['email']])->filter()->implode(' • ') }}</p>
                    @endif
                    @if ($identity['vat_bin'])
                        <p class="text-[11px] font-bold text-brand-700 tabular-nums mt-1">VAT / BIN: {{ $identity['vat_bin'] }}</p>
                    @endif
                </div>

                <div class="text-right space-y-1">
                    <span class="inline-block px-3 py-1 rounded-md bg-ink-900 text-white tabular-nums font-bold text-xs">
                        TAX INVOICE / CHALLAN
                    </span>
                    <div class="text-xs text-ink-500 mt-1">Invoice #: <strong class="text-ink-900 tabular-nums">{{ $order->order_number }}</strong></div>
                    <div class="text-xs text-ink-500">Date: <strong class="text-ink-900">{{ $order->created_at->format('d M Y') }}</strong></div>
                    <div class="text-xs">
                        Payment: 
                        <span class="font-bold uppercase {{ $order->paymentStatus?->slug === 'paid' ? 'text-emerald-600' : 'text-amber-600' }}">
                            {{ $order->paymentStatus?->name }} ({{ $order->paymentMethod?->name }})
                        </span>
                    </div>
                </div>
            </div>

            <!-- Customer & Consignment Info -->
            <div class="grid grid-cols-2 gap-6 text-xs bg-ink-50 p-6 rounded-lg border border-ink-100">
                <div>
                    <h3 class="font-bold text-ink-900 uppercase tracking-wider text-[11px] mb-2">Billed / Delivered To:</h3>
                    <div class="font-bold text-ink-900 text-sm">{{ $order->shipping_address['recipient_name'] ?? $order->customer?->name }}</div>
                    <div class="text-ink-600 mt-0.5">{{ $order->shipping_address['street_address'] ?? '' }}</div>
                    <div class="text-ink-600">{{ $order->shipping_address['city'] ?? '' }} - {{ $order->shipping_address['postal_code'] ?? '' }}</div>
                    <div class="text-ink-600 tabular-nums mt-1">Contact: {{ $order->shipping_address['recipient_phone'] ?? $order->customer?->phone }}</div>
                    @if (! empty($order->shipping_address['recipient_email']))
                        <div class="text-ink-600 text-xs mt-0.5">Email: {{ $order->shipping_address['recipient_email'] }}</div>
                    @endif
                </div>

                <div class="text-right">
                    <h3 class="font-bold text-ink-900 uppercase tracking-wider text-[11px] mb-2">Consignment Logistics:</h3>
                    <div class="text-ink-600">Total Vendor Packages: <strong>{{ $order->subOrders->count() }}</strong></div>
                    <div class="text-ink-600">Delivery Status: <strong class="text-brand-700">{{ $order->orderStatus?->name }}</strong></div>
                    <div class="text-ink-400 text-[11px] mt-2">All courier consignments verified by B2B Haat escrow protocol.</div>
                </div>
            </div>

            <!-- Packages and Items -->
            <div class="space-y-6">
                @foreach ($order->subOrders as $subOrder)
                    <div class="border border-ink-200 rounded-lg overflow-hidden">
                        <div class="bg-ink-100 px-4 py-2.5 flex justify-between items-center text-xs border-b border-ink-200">
                            <div>
                                <span class="text-ink-500">Package #:</span>
                                <strong class="tabular-nums text-ink-900">{{ $subOrder->sub_order_number }}</strong>
                                <span class="mx-2 text-ink-300">|</span>
                                <span class="text-ink-500">Vendor:</span>
                                <strong class="text-brand-700">{{ $subOrder->seller?->sellerProfile?->store_name }}</strong>
                                @if ($subOrder->seller?->sellerProfile?->trade_license_number)
                                    <span class="text-[10px] text-ink-400 tabular-nums">({{ $subOrder->seller?->sellerProfile?->trade_license_number }})</span>
                                @endif
                                @php
                                    $vendorProfile = $subOrder->seller?->sellerProfile;
                                    $vendorContact = $vendorProfile ? collect([
                                        $vendorProfile->showsContactOnInvoice($invoiceDisplay['show_seller_address']) ? $vendorProfile->business_address : null,
                                        $vendorProfile->showsContactOnInvoice($invoiceDisplay['show_seller_phone']) && $vendorProfile->business_phone ? 'Phone: '.$vendorProfile->business_phone : null,
                                    ])->filter()->implode(' • ') : '';
                                @endphp
                                @if ($vendorContact !== '')
                                    <div class="text-[11px] text-ink-500 mt-0.5" data-testid="vendor-contact">{{ $vendorContact }}</div>
                                @endif
                            </div>
                            <div>
                                @if ($subOrder->tracking_number)
                                    <span class="tabular-nums text-ink-700 text-[11px]">Courier: {{ $subOrder->courier_name }} [{{ $subOrder->tracking_number }}]</span>
                                @endif
                            </div>
                        </div>

                        <table class="w-full text-left text-xs">
                            <thead class="bg-white text-ink-500 uppercase font-semibold border-b border-ink-100">
                                <tr>
                                    <th class="py-2.5 px-4">Item & Specifications</th>
                                    <th class="py-2.5 px-4">Channel</th>
                                    <th class="py-2.5 px-4 text-center">Quantity</th>
                                    <th class="py-2.5 px-4 text-right">Unit Rate (৳)</th>
                                    <th class="py-2.5 px-4 text-right">Line Total (৳)</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-ink-100 bg-white">
                                @foreach ($subOrder->items as $item)
                                    @php
                                        $attrs = $item->variation?->attributeValues->map(fn($av) => "{$av->attribute->name}: {$av->value}")->implode(', ');
                                    @endphp
                                    <tr>
                                        <td class="py-2.5 px-4">
                                            <div class="font-bold text-ink-900">{{ $item->product?->title }}</div>
                                            @if ($attrs)
                                                <div class="text-[11px] text-ink-500">{{ $attrs }} (SKU: {{ $item->variation?->sku }})</div>
                                            @endif
                                        </td>
                                        <td class="py-2.5 px-4 uppercase text-[10px] font-bold text-ink-600">
                                            {{ $item->salesChannel?->slug === 'wholesale' ? 'Wholesale Bulk Lot' : 'Retail Consumer' }}
                                        </td>
                                        <td class="py-2.5 px-4 text-center font-bold text-ink-900">
                                            {{ $item->quantity }} {{ $item->product?->unit?->symbol ?? 'pcs' }}
                                        </td>
                                        <td class="py-2.5 px-4 text-right tabular-nums">
                                            ৳{{ number_format($item->unit_price, 2) }}
                                        </td>
                                        <td class="py-2.5 px-4 text-right tabular-nums font-bold text-ink-900">
                                            ৳{{ number_format($item->total_price, 2) }}
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endforeach
            </div>

            <!-- Financial Calculation Table -->
            <div class="flex justify-end pt-4">
                <div class="w-80 space-y-2 text-xs border-t border-ink-200 pt-4">
                    @if ($sellerScoped ?? false)
                        @php
                            $packageSubtotal = (float) $order->subOrders->sum('subtotal');
                            $packageShipping = (float) $order->subOrders->sum('shipping_amount');
                        @endphp
                        <div class="flex justify-between text-ink-600">
                            <span>Your Items Subtotal:</span>
                            <span class="tabular-nums font-bold text-ink-900">৳{{ number_format($packageSubtotal, 2) }}</span>
                        </div>
                        <div class="flex justify-between text-ink-600">
                            <span>Delivery / Freight:</span>
                            <span class="tabular-nums font-bold text-ink-800">৳{{ number_format($packageShipping, 2) }}</span>
                        </div>
                        <div class="border-t border-ink-900 pt-2 flex justify-between items-baseline text-sm">
                            <span class="font-extrabold text-ink-900">Your Packages Total:</span>
                            <span class="font-extrabold text-brand-700 text-lg tabular-nums">৳{{ number_format($packageSubtotal + $packageShipping, 2) }}</span>
                        </div>
                        <p class="text-[11px] text-ink-400">This copy shows only your packages. Order-wide discounts are not included.</p>
                    @else
                    @php
                        $rawSubtotal = $order->subOrders->sum('subtotal');
                    @endphp
                    <div class="flex justify-between text-ink-600">
                        <span>Items Subtotal:</span>
                        <span class="tabular-nums font-bold text-ink-900">৳{{ number_format($rawSubtotal > 0 ? $rawSubtotal : $order->total_amount, 2) }}</span>
                    </div>
                    @if ($order->discount_amount > 0)
                        <div class="flex justify-between text-emerald-700 font-semibold">
                            <span>Promotional Discount ({{ $order->coupon_code }}):</span>
                            <span class="tabular-nums font-bold">-৳{{ number_format($order->discount_amount, 2) }}</span>
                        </div>
                    @endif
                    <div class="flex justify-between text-ink-600">
                        <span>Delivery / Freight:</span>
                        <span class="tabular-nums {{ $order->shipping_amount == 0 ? 'text-emerald-600 font-bold' : 'text-ink-800 font-bold' }}">
                            {{ $order->shipping_amount == 0 ? 'Free Shipping' : '৳' . number_format($order->shipping_amount, 2) }}
                        </span>
                    </div>
                    <div class="flex justify-between text-ink-600">
                        <span>Applicable VAT / Tax:</span>
                        <span class="tabular-nums text-ink-500">Included</span>
                    </div>
                    <div class="border-t border-ink-900 pt-2 flex justify-between items-baseline text-sm">
                        <span class="font-extrabold text-ink-900">Total Payable:</span>
                        <span class="font-extrabold text-brand-700 text-lg tabular-nums">৳{{ number_format($order->total_amount, 2) }}</span>
                    </div>
                    @endif
                </div>
            </div>

            @if ($identity['invoice_footer_note'])
                <div class="text-[11px] text-ink-500 whitespace-pre-line border-t border-ink-100 pt-4">{{ $identity['invoice_footer_note'] }}</div>
            @endif

            <!-- Footer Signatures & Terms -->
            <div class="border-t border-ink-200 pt-8 mt-12 grid grid-cols-2 text-center text-xs text-ink-400">
                <div class="space-y-1">
                    <div class="border-b border-ink-300 w-48 mx-auto pb-6"></div>
                    <div>Prepared by {{ $identity['name'] }} System</div>
                </div>
                <div class="space-y-1">
                    <div class="border-b border-ink-300 w-48 mx-auto pb-6"></div>
                    <div>Recipient Sign & Date</div>
                </div>
            </div>
        </div>
    </div>
</body>
</html>

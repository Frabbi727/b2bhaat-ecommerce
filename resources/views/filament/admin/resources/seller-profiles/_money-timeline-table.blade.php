{{-- Money timeline rows from SellerMoneyService::timeline(); shared by the seller money page and the Money history tab. --}}
<div class="overflow-x-auto rounded-xl border border-gray-200 bg-white dark:border-white/10 dark:bg-gray-900">
    <table class="w-full text-sm">
        <thead class="border-b border-gray-200 text-left text-xs text-gray-500 dark:border-white/10 dark:text-gray-400">
            <tr>
                <th class="px-4 py-2 font-medium">Date</th>
                <th class="px-4 py-2 font-medium">What happened</th>
                <th class="px-4 py-2 text-right font-medium">Change</th>
                <th class="px-4 py-2 text-right font-medium">Balance after</th>
            </tr>
        </thead>
        <tbody class="divide-y divide-gray-100 dark:divide-white/5">
            @forelse ($timeline as $row)
                <tr>
                    <td class="whitespace-nowrap px-4 py-2.5 text-gray-600 dark:text-gray-400">{{ $row['date'] }}</td>
                    <td class="px-4 py-2.5">
                        <a href="{{ $entryUrl($row['entry_id']) }}" class="font-medium text-gray-900 hover:text-primary-600 hover:underline dark:text-gray-100 dark:hover:text-primary-400">{{ $row['event'] }}</a>
                        <span class="block text-xs text-gray-500 dark:text-gray-400">
                            {{ $row['entry_number'] }}@if ($row['sub_order_number']) · {{ $row['sub_order_number'] }}@endif
                        </span>
                    </td>
                    <td @class([
                        'whitespace-nowrap px-4 py-2.5 text-right font-mono',
                        'text-success-700 dark:text-success-400' => $row['change'] > 0,
                        'text-danger-700 dark:text-danger-400' => $row['change'] < 0,
                        'text-gray-500 dark:text-gray-400' => $row['change'] == 0,
                    ])>
                        @if ($row['moved'])
                            <span class="font-sans text-xs">moved, no change</span>
                        @else
                            {{ $row['change'] > 0 ? '+' : '' }}{{ $taka($row['change']) }}
                        @endif
                    </td>
                    <td @class([
                        'whitespace-nowrap px-4 py-2.5 text-right font-mono',
                        'text-gray-900 dark:text-gray-100' => $row['balance_after'] >= 0,
                        'text-warning-700 dark:text-warning-400' => $row['balance_after'] < 0,
                    ])>{{ $taka($row['balance_after']) }}</td>
                </tr>
            @empty
                <tr><td colspan="4" class="px-4 py-3 text-gray-500 dark:text-gray-400">{{ $emptyText }}</td></tr>
            @endforelse
        </tbody>
    </table>
</div>

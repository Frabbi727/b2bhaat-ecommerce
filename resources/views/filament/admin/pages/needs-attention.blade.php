<x-filament-panels::page>
    @if ($isAllClear)
        <x-filament::section>
            <p class="text-sm text-gray-600 dark:text-gray-300">Nothing needs attention.</p>
        </x-filament::section>
    @endif

    @if ($stuckItems->isNotEmpty())
        <x-filament::section heading="Stuck orders">
            <div class="overflow-x-auto">
                <table class="w-full text-left text-sm">
                    <thead>
                        <tr class="border-b border-gray-200 dark:border-white/10">
                            <th class="py-2 pe-4 font-medium">Reference</th>
                            <th class="py-2 pe-4 font-medium">Problem</th>
                            <th class="py-2 pe-4 font-medium">Since</th>
                            <th class="py-2"></th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($stuckItems as $item)
                            <tr wire:key="stuck-{{ $item['key'] }}" class="border-b border-gray-100 dark:border-white/5">
                                <td class="py-2 pe-4 font-medium">{{ $item['reference'] }}</td>
                                <td class="py-2 pe-4">{{ $item['reason'] }}</td>
                                <td class="py-2 pe-4 whitespace-nowrap">{{ $item['since']->format('d M Y H:i') }}</td>
                                <td class="py-2 text-end">
                                    @if ($item['action'] === 'fix_status')
                                        <x-filament::button size="sm" wire:click="fixStatus({{ $item['order_id'] }})">
                                            Fix status
                                        </x-filament::button>
                                    @else
                                        <x-filament::button size="sm" color="gray" tag="a" :href="$item['url']">
                                            Open
                                        </x-filament::button>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </x-filament::section>
    @endif

    @if ($schedulerMessage !== null || $queueStalled || $failedJobs->isNotEmpty())
        <x-filament::section heading="System">
            <div class="space-y-4">
                @if ($schedulerMessage !== null)
                    <p class="text-sm text-danger-600 dark:text-danger-400">{{ $schedulerMessage }}</p>
                @endif

                @if ($queueStalled)
                    <p class="text-sm text-danger-600 dark:text-danger-400">Background jobs aren't being processed: check the queue worker cron on the host.</p>
                @endif

                @if ($failedJobs->isNotEmpty())
                    <div class="space-y-2">
                        <h3 class="text-sm font-medium">Failed jobs</h3>
                        @foreach ($failedJobs as $failed)
                            <div wire:key="failed-{{ $failed['uuid'] }}" class="flex items-center justify-between gap-4 rounded-lg border border-gray-200 p-3 text-sm dark:border-white/10">
                                <div class="min-w-0">
                                    <p class="font-medium">{{ $failed['job'] }} · {{ $failed['failed_at']->format('d M Y H:i') }}</p>
                                    <p class="truncate text-gray-600 dark:text-gray-300">{{ $failed['error'] }}</p>
                                </div>
                                <div class="flex shrink-0 gap-2">
                                    @if ($failed['retryable'])
                                        <x-filament::button size="sm" wire:click="retryJob('{{ $failed['uuid'] }}')">
                                            Retry
                                        </x-filament::button>
                                    @endif
                                    <x-filament::button
                                        size="sm"
                                        color="danger"
                                        wire:click="forgetJob('{{ $failed['uuid'] }}')"
                                        wire:confirm="Forget this failed job? It will be deleted and cannot be retried."
                                    >
                                        Forget
                                    </x-filament::button>
                                </div>
                            </div>
                        @endforeach
                    </div>
                @endif
            </div>
        </x-filament::section>
    @endif
</x-filament-panels::page>

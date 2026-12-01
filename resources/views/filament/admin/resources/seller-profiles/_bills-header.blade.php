<div class="px-4 py-3 sm:px-6">
    <h3 class="text-base font-semibold text-gray-950 dark:text-white">Bills &amp; plan</h3>
    <dl class="mt-2 grid grid-cols-1 gap-x-6 gap-y-2 text-sm sm:grid-cols-3">
        <div>
            <dt class="text-gray-500 dark:text-gray-400">Current plan</dt>
            <dd class="font-medium text-gray-950 dark:text-white">{{ $plan }}</dd>
        </div>
        <div>
            <dt class="text-gray-500 dark:text-gray-400">Subscription</dt>
            <dd class="font-medium text-gray-950 dark:text-white">{{ $status }}</dd>
        </div>
        <div>
            <dt class="text-gray-500 dark:text-gray-400">Next payment</dt>
            <dd class="font-mono font-medium tabular-nums text-gray-950 dark:text-white">{{ $nextPayment }}</dd>
        </div>
    </dl>
</div>

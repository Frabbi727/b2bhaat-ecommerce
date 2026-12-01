{{-- One accent per state: neutral when calm, amber when something needs action, red when suspended or the books disagree. --}}
<div @class([
    'rounded-xl border p-4',
    'border-gray-200 bg-white dark:border-white/10 dark:bg-gray-900' => $status['tone'] === 'calm',
    'border-warning-300 bg-warning-50 dark:border-warning-500/40 dark:bg-warning-500/10' => $status['tone'] === 'attention',
    'border-danger-300 bg-danger-50 dark:border-danger-500/40 dark:bg-danger-500/10' => $status['tone'] === 'danger',
]) role="status">
    @foreach ($status['sentences'] as $sentence)
        <p @class([
            'text-sm',
            'text-base font-semibold' => $loop->first,
            'mt-1' => ! $loop->first,
            'text-gray-900 dark:text-gray-100' => $status['tone'] === 'calm',
            'text-warning-900 dark:text-warning-200' => $status['tone'] === 'attention',
            'text-danger-900 dark:text-danger-200' => $status['tone'] === 'danger',
        ])>{{ $sentence }}</p>
    @endforeach
</div>

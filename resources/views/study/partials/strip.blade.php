{{-- One status strip instead of an empty card per topic; details below render only when something is there. --}}
@php($items = [
    ['current', 'study.progress.current_runs', count($report['current']), 'neutral'],
    ['disruptions', 'study.progress.disruptions', array_sum($report['disruptions']), 'amber'],
    ['failed', 'study.progress.failed_jobs', count($report['failedJobs']), 'red'],
])
<ul class="mt-6 flex flex-wrap items-center gap-x-5 gap-y-2 rounded-lg border border-zinc-200 px-4 py-2.5 text-sm text-zinc-600 dark:border-white/15 dark:text-zinc-300" aria-label="{{ __('study.control.heading') }}">
    @foreach ($items as [$key, $label, $count, $tone])
        <li @if ($key === 'current') data-current-runs @endif @class([
            'flex items-center gap-1.5 rounded-md px-2 py-0.5',
            'bg-amber-100 text-amber-900 dark:bg-amber-500/25 dark:text-amber-100' => $count > 0 && $tone === 'amber',
            'bg-red-100 text-red-900 dark:bg-red-500/25 dark:text-red-100' => $count > 0 && $tone === 'red',
        ])>
            @if ($count === 0 && $tone !== 'neutral')
                <flux:icon.check variant="micro" class="text-green-700 dark:text-green-400" />
            @endif
            {{ __($label) }}: <span class="font-medium tabular-nums">{{ $count }}</span>
        </li>
    @endforeach
    <li class="sm:ms-auto">@include('study.partials.host')</li>
</ul>

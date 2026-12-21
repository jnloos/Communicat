@php($totals = $report['totals'])
@php($pct = $totals['total'] > 0 ? round($totals['done'] / $totals['total'] * 100) : 0)

<div class="mt-6 grid grid-cols-2 gap-3 lg:grid-cols-4">
    {{-- The one headline number: wider than the rest. --}}
    <flux:card size="sm" class="col-span-2">
        <flux:text size="sm">{{ __('study.progress.done') }}</flux:text>
        <div class="flex items-baseline gap-2">
            <flux:heading size="xl" class="tabular-nums" data-done>{{ $totals['done'] }} / {{ $totals['total'] }}</flux:heading>
            <span class="text-sm tabular-nums text-zinc-500 dark:text-zinc-400">{{ $pct }} %</span>
        </div>
        <div class="mt-2 h-1.5 overflow-hidden rounded-full bg-zinc-200 dark:bg-white/20" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="{{ $pct }}" aria-label="{{ __('study.progress.done') }}">
            <div class="h-full rounded-full bg-green-600 dark:bg-green-400" style="width: {{ $pct }}%"></div>
        </div>
        <flux:text size="sm" class="mt-2">{{ __('study.progress.breakdown', ['started' => $totals['started'], 'open' => $totals['open'], 'given_up' => $totals['given_up']]) }}</flux:text>
    </flux:card>
    <flux:card size="sm">
        <flux:text size="sm">{{ __('study.progress.pace') }}</flux:text>
        <flux:heading size="lg" class="tabular-nums">{{ __('study.progress.turns_per_hour', ['count' => $report['turnsPerHour']]) }}</flux:heading>
        <flux:text size="sm">{{ __('study.progress.eta') }}: {{ $report['hoursLeft'] === null ? '–' : __('study.progress.hours', ['hours' => number_format($report['hoursLeft'], 1, ',', '.')]) }}</flux:text>
    </flux:card>
    <flux:card size="sm">
        <flux:text size="sm">{{ __('study.progress.last_turn') }}</flux:text>
        <flux:heading size="lg">{{ $report['lastTurnAt'] === null ? __('study.progress.none_yet') : \Illuminate\Support\Carbon::parse($report['lastTurnAt'])->diffForHumans() }}</flux:heading>
        <flux:text size="sm">{{ __('study.progress.queued', ['count' => $report['queued']]) }}</flux:text>
        <p data-worker-signal @if ($snapshot->workerSilent()) data-worker-stale @endif
            @class(['text-sm', 'text-zinc-500 dark:text-zinc-400' => ! $snapshot->workerSilent(), 'font-medium text-red-600 dark:text-red-400' => $snapshot->workerSilent()])>
            {{ $snapshot->workerSeenAt === null ? __('study.progress.no_signal') : __('study.progress.worker_signal', ['ago' => $snapshot->workerSeenAt->diffForHumans()]) }}
        </p>
    </flux:card>
</div>

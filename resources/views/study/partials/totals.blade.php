{{-- Thesis study, see docs/study.md. --}}
@php($totals = $report['totals'])

<div class="mt-6 grid grid-cols-2 gap-3 sm:grid-cols-4">
    <flux:card size="sm">
        <flux:text size="sm">{{ __('study.progress.done') }}</flux:text>
        <flux:heading size="lg" class="tabular-nums" data-done>{{ $totals['done'] }} / {{ $totals['total'] }}</flux:heading>
        <flux:text size="sm">{{ __('study.progress.breakdown', ['started' => $totals['started'], 'open' => $totals['open'], 'given_up' => $totals['given_up']]) }}</flux:text>
    </flux:card>
    <flux:card size="sm">
        <flux:text size="sm">{{ __('study.progress.pace') }}</flux:text>
        <flux:heading size="lg" class="tabular-nums">{{ __('study.progress.turns_per_hour', ['count' => $report['turnsPerHour']]) }}</flux:heading>
    </flux:card>
    <flux:card size="sm">
        <flux:text size="sm">{{ __('study.progress.eta') }}</flux:text>
        <flux:heading size="lg" class="tabular-nums">
            {{ $report['hoursLeft'] === null ? '–' : __('study.progress.hours', ['hours' => number_format($report['hoursLeft'], 1, ',', '.')]) }}
        </flux:heading>
    </flux:card>
    <flux:card size="sm">
        <flux:text size="sm">{{ __('study.progress.last_turn') }}</flux:text>
        <flux:heading size="lg">{{ $report['lastTurnAt'] === null ? '–' : \Illuminate\Support\Carbon::parse($report['lastTurnAt'])->diffForHumans() }}</flux:heading>
        <flux:text size="sm">{{ __('study.progress.queued', ['count' => $report['queued']]) }}</flux:text>
        <p data-worker-signal @if ($snapshot->workerSilent()) data-worker-stale @endif
            @class(['text-sm', 'text-zinc-500 dark:text-zinc-400' => ! $snapshot->workerSilent(), 'text-red-600 dark:text-red-400' => $snapshot->workerSilent()])>
            {{ __('study.progress.worker_signal', ['ago' => $snapshot->workerSeenAt?->diffForHumans() ?? '–']) }}
        </p>
    </flux:card>
</div>

{{-- Thesis study, see docs/study.md. --}}
<div class="mt-6 grid gap-6 lg:grid-cols-2">
    <flux:card>
        <flux:heading>{{ __('study.progress.disruptions') }}</flux:heading>
        @forelse ($report['disruptions'] as $kind => $count)
            <div class="mt-2 flex justify-between text-sm"><span class="font-mono">{{ $kind }}</span><span class="tabular-nums">{{ $count }}</span></div>
        @empty
            <flux:text class="mt-2">{{ __('study.progress.none') }}</flux:text>
        @endforelse
    </flux:card>
    <flux:card>
        <flux:heading>{{ __('study.progress.failed_jobs') }}</flux:heading>
        @forelse ($report['failedJobs'] as $failed)
            <div class="mt-2 text-sm">
                <span class="font-medium">#{{ $failed['project'] ?? '?' }}</span>
                <span class="tabular-nums text-zinc-500 dark:text-zinc-400">{{ $failed['at'] }}</span>
                <div class="truncate font-mono text-xs" title="{{ $failed['reason'] }}">{{ $failed['reason'] }}</div>
            </div>
        @empty
            <flux:text class="mt-2">{{ __('study.progress.none') }}</flux:text>
        @endforelse
    </flux:card>
</div>

{{-- Only the halves that have something to say; the strip carries the zeros. --}}
@php($hasDisruptions = $report['disruptions'] !== [])
@php($hasFailed = $report['failedJobs'] !== [])
@if ($hasDisruptions || $hasFailed)
    <flux:card>
        <div @class(['grid gap-6', 'sm:grid-cols-2' => $hasDisruptions && $hasFailed])>
            @if ($hasDisruptions)
                <div>
                    <flux:heading>{{ __('study.progress.disruptions') }}</flux:heading>
                    @foreach ($report['disruptions'] as $kind => $count)
                        <div class="mt-2 flex justify-between text-sm"><span class="font-mono">{{ $kind }}</span><span class="tabular-nums">{{ $count }}</span></div>
                    @endforeach
                </div>
            @endif
            @if ($hasFailed)
                <div>
                    <flux:heading>{{ __('study.progress.failed_jobs') }}</flux:heading>
                    @foreach ($report['failedJobs'] as $failed)
                        <div class="mt-2 text-sm">
                            <span class="font-medium">#{{ $failed['project'] ?? '?' }}</span>
                            <span class="tabular-nums text-zinc-500 dark:text-zinc-400">{{ $failed['at'] }}</span>
                            <div class="truncate font-mono text-xs" title="{{ $failed['reason'] }}">{{ $failed['reason'] }}</div>
                        </div>
                    @endforeach
                </div>
            @endif
        </div>
    </flux:card>
@endif

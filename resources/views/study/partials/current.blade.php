{{-- Thesis study, see docs/study.md. --}}
<div class="mt-3 grid gap-3">
    <flux:card size="sm" data-current-runs>
        <flux:text size="sm">{{ __('study.progress.current_runs') }}</flux:text>
        @forelse ($report['current'] as $run)
            <div class="text-sm tabular-nums">{{ __('study.progress.current_run', ['id' => $run['id'], 'pipeline' => __("pipelines.{$run['pipeline']}"), 'spoken' => $run['spoken'], 'budget' => $run['budget']]) }}</div>
        @empty
            <flux:text class="mt-1">{{ __('study.progress.none') }}</flux:text>
        @endforelse
    </flux:card>
</div>

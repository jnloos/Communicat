@if (count($report['current']) > 0)
    <flux:card>
        <flux:heading>{{ __('study.progress.current_runs') }}</flux:heading>
        @foreach ($report['current'] as $run)
            <div class="mt-2 text-sm tabular-nums">{{ __('study.progress.current_run', ['id' => $run['id'], 'pipeline' => __("pipelines.{$run['pipeline']}"), 'spoken' => $run['spoken'], 'budget' => $run['budget']]) }}</div>
        @endforeach
    </flux:card>
@endif

{{-- Thesis study, see docs/study.md. Finished of all runs per batch, tinted like the main grid. --}}
@if ($report['batches'] !== [])
    <flux:card class="mt-6 overflow-x-auto" data-batches>
        <flux:heading>{{ __('study.progress.batches.heading') }}</flux:heading>
        <table class="mt-3 text-sm tabular-nums">
            <caption class="sr-only">{{ __('study.progress.batches.caption') }}</caption>
            <thead>
                <tr class="text-start text-zinc-500 dark:text-zinc-400">
                    <th scope="col" class="px-2 py-1 text-start font-normal">{{ __('study.progress.batches.batch') }}</th>
                    @foreach ($states as $state => $classes)
                        <th scope="col" class="px-2 py-1 text-end font-normal">{{ __("study.progress.legend.{$state}") }}</th>
                    @endforeach
                </tr>
            </thead>
            <tbody>
                @foreach ($report['batches'] as $batch => $counts)
                    <tr data-batch="{{ $batch }}">
                        <th scope="row" class="px-2 py-1 text-start font-medium">{{ $batch }}</th>
                        @foreach ($states as $state => $classes)
                            <td class="rounded px-2 py-1 text-end {{ $counts[$state] > 0 ? $classes : 'text-zinc-500 dark:text-zinc-400' }}">
                                {{ $state === 'done' ? $counts['done'].'/'.$counts['total'] : $counts[$state] }}
                            </td>
                        @endforeach
                    </tr>
                @endforeach
            </tbody>
        </table>
    </flux:card>
@endif

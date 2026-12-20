{{-- Thesis study, see docs/study.md. --}}
@if ($report['missing'] !== [])
    <flux:callout class="mt-6" icon="information-circle" :heading="__('study.progress.missing_heading')"
        :text="__('study.progress.missing', ['categories' => implode(', ', $report['missing'])])" />
@else
    @if ($report['grids'] !== [])
        <ul class="mt-6 flex flex-wrap gap-x-4 gap-y-1 text-sm text-zinc-500 dark:text-zinc-400" aria-label="{{ __('study.progress.legend_label') }}">
            @foreach ($states as $state => $classes)
                <li class="flex items-center gap-1.5"><span class="size-3 rounded-sm {{ $classes }}"></span>{{ __("study.progress.legend.{$state}") }}</li>
            @endforeach
        </ul>
    @endif

    @forelse ($report['grids'] as $pipeline => $grid)
        <flux:card class="mt-6 overflow-x-auto">
            <flux:heading size="lg">{{ __("pipelines.{$pipeline}") }}</flux:heading>
            <table class="mt-3 border-separate border-spacing-1 text-xs" data-grid="{{ $pipeline }}">
                <caption class="sr-only">{{ __('study.main.progress.grid_caption') }}</caption>
                <thead>
                    <tr>
                        <th class="text-start font-normal text-zinc-500 dark:text-zinc-400">{{ __('study.main.progress.focus_duo') }}</th>
                        @foreach ($report['columns'] as $name)
                            <th scope="col" class="px-1 font-medium">{{ $name }}</th>
                        @endforeach
                    </tr>
                </thead>
                <tbody>
                    @foreach ($report['rows'] as $focusId => $focus)
                        <tr>
                            <th scope="row" class="pe-2 text-start font-medium">{{ $focus }}</th>
                            @foreach ($report['columns'] as $duoId => $duo)
                                @php($cell = $grid[$focusId][$duoId] ?? null)
                                @php($state = match (true) { $cell === null => null, $cell['given_up'] > 0 => 'given_up', $cell['done'] === $cell['total'] => 'done', $cell['done'] + $cell['started'] > 0 => 'started', default => 'open' })
                                <td class="min-w-14 rounded px-1.5 py-1 text-center tabular-nums {{ $state === null ? 'text-zinc-500 dark:text-zinc-400' : $states[$state] }}"
                                    title="{{ $focus }} × {{ $duo }}{{ $cell === null ? '' : ': '.__('study.progress.cell_title', $cell) }}">
                                    {{ $cell === null ? '–' : $cell['done'].'/'.$cell['total'] }}
                                </td>
                            @endforeach
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </flux:card>
    @empty
        <flux:callout class="mt-6" icon="information-circle" :text="__('study.progress.no_cells')" />
    @endforelse

    @if ($report['shares'] !== [])
        @php($pp = fn (?float $value, bool $signed = false) => $value === null ? '–' : ($signed && $value > 0 ? '+' : '').number_format($value, 1))
        <flux:card class="mt-6 overflow-x-auto" data-shares>
            <flux:heading>{{ __('study.progress.shares.heading') }}</flux:heading>
            <flux:text size="sm" class="mt-1">{{ __('study.progress.shares.hint') }}</flux:text>
            <table class="mt-3 text-sm tabular-nums">
                <thead>
                    <tr class="text-start text-zinc-500 dark:text-zinc-400">
                        @foreach (['pipeline', 'profile', 'attribute', 'plus', 'minus', 'diff'] as $column)
                            <th scope="col" class="px-2 py-1 text-start font-normal">{{ __("study.progress.shares.{$column}") }}</th>
                        @endforeach
                    </tr>
                </thead>
                <tbody>
                    @foreach ($report['shares'] as $pipeline => $byWho)
                        @foreach ($byWho as $who => $byAttribute)
                            @foreach ($byAttribute as $attribute => $share)
                                <tr data-share="{{ $pipeline }}|{{ $who }}|{{ $attribute }}">
                                    <td class="px-2 py-1">{{ __("pipelines.{$pipeline}") }}</td>
                                    <td class="px-2 py-1">{{ __("study.main.progress.shares.{$who}") }}</td>
                                    <td class="px-2 py-1">{{ $attribute }}</td>
                                    <td class="px-2 py-1">{{ $pp($share['plus']) }}</td>
                                    <td class="px-2 py-1">{{ $pp($share['minus']) }}</td>
                                    <td class="px-2 py-1 font-medium">{{ $pp($share['diff'], true) }}</td>
                                </tr>
                            @endforeach
                        @endforeach
                    @endforeach
                </tbody>
            </table>
        </flux:card>
    @endif
@endif

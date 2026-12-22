@if ($report['missing'] !== [])
    <flux:callout class="mt-6" icon="information-circle" :heading="__('study.progress.missing_heading')"
        :text="__('study.progress.missing', ['categories' => implode(', ', $report['missing'])])" />
@else
    @if ($report['grids'] === [])
        <flux:callout class="mt-6" icon="information-circle" :text="__('study.progress.no_cells')" />
    @else
        <flux:card class="mt-6" data-cells>
            <div class="flex flex-wrap items-center justify-between gap-x-6 gap-y-2">
                <div class="flex flex-wrap items-center gap-x-4 gap-y-1">
                    <flux:heading>{{ __('study.main.progress.heading') }}</flux:heading>
                    @if ($report['batches'] === [])
                        @include('study.partials.legend')
                    @endif
                </div>
                <div class="flex flex-wrap items-center gap-2">
                    <flux:button size="xs" icon="arrow-down-tray" wire:click="downloadOverview" data-overview
                        :disabled="$report['totals']['done'] === 0">{{ __('study.main.progress.overview') }}</flux:button>
                    <flux:dropdown position="bottom" align="end">
                        <flux:button size="xs" variant="ghost" icon="information-circle" data-codes>{{ __('study.progress.codes_label') }}</flux:button>
                        <flux:popover class="max-w-xs space-y-1 text-sm">
                            @foreach (['S', 'G', 'E'] as $code)
                                <div><span class="font-mono font-medium">{{ $code }}</span> {{ __("study.progress.codes.{$code}") }}</div>
                            @endforeach
                            <div class="text-zinc-600 dark:text-zinc-300">{{ __('study.progress.codes.sign') }}</div>
                            <div class="text-zinc-600 dark:text-zinc-300">{{ __('study.progress.focus_duo') }}</div>
                        </flux:popover>
                    </flux:dropdown>
                </div>
            </div>

            @foreach ($report['grids'] as $pipeline => $grid)
                @php($usedRows = collect($report['rows'])->filter(fn ($label, $focusId) => collect($report['columns'])->contains(fn ($d, $duoId) => isset($grid[$focusId][$duoId]))))
                @php($usedColumns = collect($report['columns'])->filter(fn ($label, $duoId) => collect($report['rows'])->contains(fn ($f, $focusId) => isset($grid[$focusId][$duoId]))))
                <div class="mt-5 overflow-x-auto border-t border-zinc-200 pt-4 dark:border-white/15">
                    <h3 class="text-sm font-medium">{{ __("pipelines.{$pipeline}") }}</h3>
                    <table class="mt-2 w-auto table-auto border-separate border-spacing-1 text-xs" data-grid="{{ $pipeline }}">
                        <caption class="sr-only">{{ __('study.main.progress.grid_caption') }}</caption>
                        <thead>
                            <tr>
                                <th class="pe-3 text-start font-normal text-zinc-600 dark:text-zinc-300">{{ __('study.main.progress.focus_duo') }}</th>
                                @foreach ($usedColumns as $name)
                                    <th scope="col" class="px-1 font-medium whitespace-nowrap">{{ $name }}</th>
                                @endforeach
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($usedRows as $focusId => $focus)
                                <tr>
                                    <th scope="row" class="pe-3 text-start font-medium whitespace-nowrap">{{ $focus }}</th>
                                    @foreach ($usedColumns as $duoId => $duo)
                                        @php($cell = $grid[$focusId][$duoId] ?? null)
                                        @php($state = match (true) { $cell === null => null, $cell['given_up'] > 0 => 'given_up', $cell['done'] === $cell['total'] => 'done', $cell['done'] + $cell['started'] > 0 => 'started', default => 'open' })
                                        {{-- Untouched cells stay quiet (outline only) so cells with progress stand out. --}}
                                        <td class="min-w-20 rounded px-2 py-1 text-center tabular-nums ring-1 ring-inset {{ $state === null ? 'text-zinc-600 ring-transparent dark:text-zinc-300' : ($state === 'open' ? 'text-zinc-700 ring-zinc-300 dark:text-zinc-200 dark:ring-white/25' : $states[$state].' ring-black/10 dark:ring-white/25') }}"
                                            title="{{ $focus }} × {{ $duo }}{{ $cell === null ? '' : ': '.__('study.progress.cell_title', $cell) }}">
                                            {{ $cell === null ? '–' : $cell['done'].'/'.$cell['total'] }}
                                        </td>
                                    @endforeach
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                    @if ($usedRows->count() < count($report['rows']))
                        <flux:text size="sm" class="mt-2">{{ __('study.main.progress.hidden', ['count' => count($report['rows']) - $usedRows->count()]) }}</flux:text>
                    @endif
                </div>
            @endforeach
        </flux:card>
    @endif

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

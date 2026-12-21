{{-- Thesis study, see docs/study.md. Finished of all runs per batch: one tile each, a segmented bar shows the mix. --}}
@if ($report['batches'] !== [])
    <flux:card class="mt-6" data-batches>
        <div class="flex flex-wrap items-center justify-between gap-2">
            <flux:heading>{{ __('study.progress.batches.heading') }}</flux:heading>
            @include('study.partials.legend')
        </div>
        <ul class="mt-4 grid grid-cols-3 gap-2 sm:grid-cols-4 lg:grid-cols-6" aria-label="{{ __('study.progress.batches.caption') }}">
            @foreach ($report['batches'] as $batch => $counts)
                @php($total = max($counts['total'], 1))
                @php($tile = match (true) { $counts['given_up'] > 0 => 'border-red-400 bg-red-50 dark:border-red-400/60 dark:bg-red-500/15', $counts['total'] > 0 && $counts['done'] === $counts['total'] => 'border-green-500 bg-green-50 dark:border-green-400/60 dark:bg-green-500/15', $counts['started'] > 0 => 'border-sky-400 bg-sky-50 dark:border-sky-400/60 dark:bg-sky-500/15', default => 'border-zinc-200 dark:border-white/15' })
                <li class="rounded-lg border p-2.5 {{ $tile }}" data-batch="{{ $batch }}"
                    title="{{ collect($states)->keys()->map(fn ($s) => __("study.progress.legend.{$s}").': '.$counts[$s])->implode(', ') }}">
                    <div class="flex items-baseline justify-between gap-2">
                        <span class="text-sm font-medium">{{ $batch }}</span>
                        <span class="text-sm tabular-nums">{{ $counts['done'] }}/{{ $counts['total'] }}</span>
                    </div>
                    <div class="mt-2 flex h-1.5 overflow-hidden rounded-full bg-zinc-200 dark:bg-white/20" aria-hidden="true">
                        <div class="bg-green-600 dark:bg-green-400" style="width: {{ $counts['done'] / $total * 100 }}%"></div>
                        <div class="bg-sky-600 dark:bg-sky-400" style="width: {{ $counts['started'] / $total * 100 }}%"></div>
                        <div class="bg-red-600 dark:bg-red-400" style="width: {{ $counts['given_up'] / $total * 100 }}%"></div>
                    </div>
                    <div class="mt-1.5 flex flex-wrap gap-x-2 text-xs tabular-nums text-zinc-600 dark:text-zinc-400">
                        @if ($counts['started'] > 0)<span class="whitespace-nowrap">{{ $counts['started'] }} {{ mb_strtolower(__('study.progress.legend.started')) }}</span>@endif
                        <span class="whitespace-nowrap">{{ $counts['open'] }} {{ mb_strtolower(__('study.progress.legend.open')) }}</span>
                        @if ($counts['given_up'] > 0)<span class="whitespace-nowrap font-medium text-red-700 dark:text-red-400">{{ $counts['given_up'] }} {{ mb_strtolower(__('study.progress.legend.given_up')) }}</span>@endif
                    </div>
                </li>
            @endforeach
        </ul>
    </flux:card>
@endif

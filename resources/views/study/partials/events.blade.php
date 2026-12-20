{{-- Thesis study, see docs/study.md. --}}
<flux:card class="mt-6" data-events>
    <flux:heading>{{ __('study.progress.events') }}</flux:heading>
    @if ($snapshot->recentEvents->isNotEmpty())
        <ul class="mt-2 space-y-2">
            @foreach ($snapshot->recentEvents as $event)
                <li class="flex items-baseline gap-3 text-sm">
                    <flux:badge size="sm" class="shrink-0" :color="['crit' => 'red', 'warn' => 'amber', 'ok' => 'green', 'info' => 'zinc'][$event->level] ?? 'zinc'">{{ __("study.progress.levels.{$event->level}") }}</flux:badge>
                    <time class="shrink-0 tabular-nums text-zinc-500 dark:text-zinc-400" datetime="{{ $event->created_at->toIso8601String() }}">{{ $event->created_at->format('d.m. H:i') }}</time>
                    <span class="min-w-0 break-words">{{ $event->message === '' ? __("study.watch.kind.{$event->kind}") : $event->message }}</span>
                </li>
            @endforeach
        </ul>
    @else
        <flux:text class="mt-2">{{ __('study.progress.none') }}</flux:text>
    @endif
</flux:card>

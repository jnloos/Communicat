<flux:card data-events>
    <flux:heading>{{ __('study.progress.events') }}</flux:heading>
    @if ($snapshot->recentEvents->isNotEmpty())
        <ul class="mt-3 divide-y divide-zinc-200 dark:divide-white/10">
            @foreach ($snapshot->recentEvents as $event)
                @php($old = $event->created_at->lt(now()->subHour()))
                {{-- The title is the first line of the message, the body the rest. --}}
                <li @class(['flex items-baseline gap-3 py-2 text-sm first:pt-0 last:pb-0', 'text-zinc-600 dark:text-zinc-400' => $old]) @if ($old) title="{{ __('study.progress.events_older') }}" @endif>
                    <flux:badge size="sm" class="shrink-0" :color="$old ? 'zinc' : (['crit' => 'red', 'warn' => 'amber', 'ok' => 'green', 'info' => 'zinc'][$event->level] ?? 'zinc')">{{ __("study.progress.levels.{$event->level}") }}</flux:badge>
                    <span class="min-w-0 flex-1 whitespace-pre-line break-words">{{ $event->message === '' ? __("study.watch.kind.{$event->kind}") : $event->message }}</span>
                    <time class="shrink-0 text-end tabular-nums text-zinc-600 dark:text-zinc-400" datetime="{{ $event->created_at->toIso8601String() }}" title="{{ $event->created_at->format('d.m.Y H:i') }}">{{ $event->created_at->diffForHumans(short: true) }}</time>
                </li>
            @endforeach
        </ul>
    @else
        <flux:text class="mt-1" size="sm">{{ __('study.progress.none') }}</flux:text>
    @endif
</flux:card>

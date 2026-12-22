{{-- The console's one control slot. Every button asks for confirmation first; a button that cannot act is disabled and says why. --}}
<flux:card data-control>
    <flux:heading>{{ __('study.control.heading') }}</flux:heading>

    <div class="mt-3 space-y-3">
        <div class="flex flex-wrap items-center gap-2" data-row-study>
            <span class="w-14 shrink-0 text-sm text-zinc-600 dark:text-zinc-300">{{ __('study.control.row_study') }}</span>
            @if (! $snapshot->paused)
                {{-- Always enabled, as a safety action; filled amber only while something runs. --}}
                <flux:button size="sm" icon="pause" wire:click="askToPause" data-pause
                    :class="$snapshot->remaining() > 0 ? 'bg-amber-500! text-amber-950! hover:bg-amber-400! border-transparent!' : ''">{{ __('study.progress.pause') }}</flux:button>
            @else
                <flux:button size="sm" icon="play" variant="primary" wire:click="askToResume" data-resume>{{ __('study.progress.resume') }}</flux:button>
            @endif
        </div>

        <div class="flex flex-wrap items-center gap-2" data-row-feed>
            <span class="w-14 shrink-0 text-sm text-zinc-600 dark:text-zinc-300">{{ __('study.control.row_feed') }}</span>
            @if ($control['feed'] === null && $control['next'] !== null)
                <flux:button size="sm" icon="play" variant="primary" wire:click="askToStart" data-start-feed>{{ __('study.control.start.label') }}</flux:button>
            @else
                <flux:button size="sm" icon="play" disabled data-start-off>{{ __('study.control.start.label') }}</flux:button>
            @endif

            @if ($control['feed'] !== null)
                <flux:button size="sm" icon="stop" variant="danger" wire:click="askToStopFeed" data-stop-feed>{{ __('study.control.stop.button') }}</flux:button>
            @else
                <flux:button size="sm" icon="stop" disabled data-feed-stop-off>{{ __('study.control.stop.button') }}</flux:button>
            @endif
        </div>
    </div>

    <div class="mt-3 space-y-1 text-sm text-zinc-600 dark:text-zinc-300" data-feed>
        <p>
            @if ($control['feed'] === null)
                {{ __('study.control.feed_none') }}
            @else
                {{ __('study.control.feed_active', ['study' => $control['feed']['study'], 'batch' => $control['feed']['batch'], 'order' => __($control['feed']['shuffle'] ? 'study.control.order_shuffled' : 'study.control.order_by_id'), 'started' => \Illuminate\Support\Carbon::parse($control['feed']['started_at'])->diffForHumans()]) }}
            @endif
        </p>
        @if ($control['feed'] !== null || $control['next'] === null)
            <p data-start>{{ __('study.control.no_startable') }}</p>
        @endif
    </div>

    @if ($control['givenUp']->isNotEmpty())
        <div class="mt-4 border-t border-zinc-200 pt-4 dark:border-white/10" data-given-up>
            <div class="flex flex-wrap items-center justify-between gap-2">
                <flux:heading size="sm">{{ __('study.control.given_up_heading') }}</flux:heading>
                <flux:button size="xs" wire:click="askToContinueAll" data-continue-all>{{ __('study.control.continue_all.button') }}</flux:button>
            </div>
            @foreach ($control['givenUp']->take(20) as $run)
                <div class="mt-2 flex items-center justify-between gap-2 text-sm tabular-nums" data-given-up-run="{{ $run['id'] }}">
                    <span>{{ __('study.control.run', $run) }}</span>
                    <span class="flex gap-2">
                        <flux:button size="xs" wire:click="askToContinue({{ $run['id'] }})" data-continue>{{ __('study.control.continue.button') }}</flux:button>
                        <flux:button size="xs" wire:click="askToReplace({{ $run['id'] }})" data-replace>{{ __('study.control.replace.button') }}</flux:button>
                    </span>
                </div>
            @endforeach
            @if ($control['givenUp']->count() > 20)
                <flux:text class="mt-2" size="sm">{{ __('study.control.given_up_more', ['count' => $control['givenUp']->count() - 20]) }}</flux:text>
            @endif
        </div>
    @endif
</flux:card>

{{-- Thesis study, see docs/study.md. --}}
{{-- The console's controls. Every button asks for confirmation first. --}}
<flux:card class="mt-6" data-control>
    <flux:heading>{{ __('study.control.heading') }}</flux:heading>

    <div class="mt-3 flex flex-wrap items-center gap-3" data-feed>
        <flux:text class="min-w-0 flex-1">
            @if ($control['feed'] === null)
                {{ __('study.control.feed_none') }}
            @else
                {{ __('study.control.feed_active', ['study' => $control['feed']['study'], 'batch' => $control['feed']['batch'], 'seed' => $control['feed']['order_seed'] ?? __('study.control.no_seed'), 'started' => \Illuminate\Support\Carbon::parse($control['feed']['started_at'])->diffForHumans()]) }}
            @endif
        </flux:text>
        @if ($control['feed'] !== null)
            <flux:button size="sm" icon="stop" wire:click="askToStopFeed" data-stop-feed>{{ __('study.control.stop.button') }}</flux:button>
        @endif
    </div>

    <div class="mt-3 flex flex-wrap items-center gap-2" data-start>
        @if ($control['feed'] !== null || $control['next'] === null)
            <flux:text>{{ __('study.control.no_startable') }}</flux:text>
        @else
            <flux:button size="sm" icon="play" variant="primary" wire:click="askToStart" data-start-feed>{{ __('study.control.start.label') }}</flux:button>
        @endif
    </div>

    <div class="mt-4" data-given-up>
        <div class="flex flex-wrap items-center justify-between gap-2">
            <flux:text size="sm">{{ __('study.control.given_up_heading') }}</flux:text>
            @if ($control['givenUp']->isNotEmpty())
                <flux:button size="xs" wire:click="askToContinueAll" data-continue-all>{{ __('study.control.continue_all.button') }}</flux:button>
            @endif
        </div>
        @forelse ($control['givenUp']->take(20) as $run)
            <div class="mt-2 flex items-center justify-between gap-2 text-sm tabular-nums" data-given-up-run="{{ $run['id'] }}">
                <span>{{ __('study.control.run', $run) }}</span>
                <span class="flex gap-2">
                    <flux:button size="xs" wire:click="askToContinue({{ $run['id'] }})" data-continue>{{ __('study.control.continue.button') }}</flux:button>
                    <flux:button size="xs" wire:click="askToReplace({{ $run['id'] }})" data-replace>{{ __('study.control.replace.button') }}</flux:button>
                </span>
            </div>
        @empty
            <flux:text class="mt-1">{{ __('study.control.given_up_none') }}</flux:text>
        @endforelse
        @if ($control['givenUp']->count() > 20)
            <flux:text class="mt-2" size="sm">{{ __('study.control.given_up_more', ['count' => $control['givenUp']->count() - 20]) }}</flux:text>
        @endif
    </div>
</flux:card>

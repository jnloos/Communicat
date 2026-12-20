{{-- Thesis study, see docs/study.md. --}}
<x-page-header :heading="__('study.progress.heading')" :subheading="__('study.progress.subheading')">
    <x-slot:actions>
        <div class="flex flex-wrap items-center gap-2">
            @if (! $snapshot->paused)
                <flux:button size="sm" icon="pause" wire:click="askToPause" data-pause>{{ __('study.progress.pause') }}</flux:button>
            @else
                <flux:button size="sm" icon="play" variant="primary" wire:click="askToResume" data-resume>{{ __('study.progress.resume') }}</flux:button>
            @endif
        </div>
    </x-slot:actions>
</x-page-header>

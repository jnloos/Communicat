{{-- Thesis study, see docs/study.md. --}}
<div class="mx-auto w-full max-w-6xl">
    @if ($dashboard === null)
        <flux:callout icon="information-circle" :text="__('study.progress.no_studies')" />
    @else
        @if (count($studies) > 1)
            {{-- Picks the study whose dashboard shows and whose batches the start button feeds. --}}
            <flux:select size="sm" class="max-w-48" wire:model.live="study" :aria-label="__('study.control.start.study')" data-start-study>
                @foreach ($studies as $name)
                    <flux:select.option :value="$name">{{ $name }}</flux:select.option>
                @endforeach
            </flux:select>
        @endif

        <livewire:is :component="$dashboard" :study="$study" :key="$study" />
    @endif
</div>

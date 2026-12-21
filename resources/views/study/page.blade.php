<div class="relative mx-auto w-full max-w-6xl">
    @if ($dashboard === null)
        <flux:callout icon="information-circle" :text="__('study.progress.no_studies')" />
    @else
        @if (count($studies) > 1)
            {{-- Picks the study whose dashboard shows and whose batches the start button feeds. --}}
            <div class="mb-2 flex items-center justify-end gap-2 sm:absolute sm:end-0 sm:top-1.5 sm:z-10 sm:mb-0">
                <label for="study-select" class="text-sm text-zinc-600 dark:text-zinc-400">{{ __('study.progress.study_label') }}</label>
                <flux:select id="study-select" size="sm" class="max-w-40" wire:model.live="study" :aria-label="__('study.control.start.study')" data-start-study>
                    @foreach ($studies as $name)
                        <flux:select.option :value="$name">{{ $name }}</flux:select.option>
                    @endforeach
                </flux:select>
            </div>
        @endif

        <livewire:is :component="$dashboard" :study="$study" :key="$study" />
    @endif
</div>

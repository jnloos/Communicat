{{-- Thesis study, see docs/study.md. Folder or upload, preview, confirm; the writing runs in ApplyWave. --}}
@php($failed = $applyingWave?->hasFailed() ?? false)
@php($writing = $applyingWave !== null && ! $applyingWave->isApplied() && ! $failed)

<section class="mx-auto w-full max-w-6xl" @if ($writing) wire:poll.5s @endif>
    <x-page-header :heading="__('study.plan.heading')" :subheading="__('study.plan.subheading')">
        <x-slot:actions>
            <flux:button size="sm" icon="arrow-left" :href="route('study.progress')" wire:navigate>{{ __('study.plan.back') }}</flux:button>
        </x-slot:actions>
    </x-page-header>

    @if ($failed)
        <flux:callout class="mt-6" variant="danger" icon="exclamation-triangle" data-failed
            :heading="__('study.plan.failed', ['done' => $written, 'total' => $applyingWave->plannedRuns()])" :text="$applyingWave->failed_reason" />
    @elseif ($applyingWave !== null)
        <flux:callout class="mt-6" :variant="$writing ? 'secondary' : 'success'" :icon="$writing ? 'loading' : 'check-circle'" data-applying
            :heading="$writing
                ? __('study.plan.applying', ['done' => $written, 'total' => $applyingWave->plannedRuns()])
                : __('study.plan.applied', ['total' => $written])" />
    @endif

    <flux:card class="mt-6 space-y-4">
        <flux:radio.group wire:model.live="source" variant="segmented" :label="__('study.plan.source')">
            <flux:radio value="folder" :label="__('study.plan.source_folder')" />
            <flux:radio value="upload" :label="__('study.plan.source_upload')" />
        </flux:radio.group>

        @if ($source === 'folder')
            @if ($folders === [])
                <flux:text data-no-folders>{{ __('study.plan.no_folders') }}</flux:text>
            @else
                <flux:select wire:model="folder" :label="__('study.plan.folder')" :description="__('study.plan.folder_hint')">
                    @foreach ($folders as $name)
                        <flux:select.option :value="$name">{{ $name }}</flux:select.option>
                    @endforeach
                </flux:select>
            @endif
        @else
            <flux:file-upload wire:model="manifest" accept=".json,application/json" :label="__('study.plan.manifest')">
                <flux:file-upload.dropzone inline role="button" :aria-label="__('study.plan.manifest')"
                    :heading="$manifest?->getClientOriginalName() ?? __('study.plan.dropzone_heading')"
                    :text="__('study.plan.dropzone_text', ['mb' => $maxMegabytes])" />
            </flux:file-upload>
        @endif

        <div class="grid gap-4 sm:grid-cols-3">
            <flux:input type="number" min="1" wire:model="wave" :label="__('study.plan.wave')" />
            <flux:input type="number" min="1" wire:model="from" :label="__('study.plan.from')" />
            <flux:input type="number" min="1" wire:model="to" :label="__('study.plan.to')" />
        </div>

        @php($canOverride = $overview !== [] && $overview['problems'] !== [] && $overview['can_override'])
        @if ($canOverride)
            <div class="space-y-3" data-override>
                <flux:checkbox wire:model.live="override" :label="__('study.plan.override')" :description="__('study.plan.override_hint')" />
                @if ($override)
                    <flux:textarea wire:model="reason" rows="2" :label="__('study.plan.reason')" :description="__('study.plan.reason_hint')" required />
                @endif
            </div>
        @endif

        @php($blocked = $overview === [] ? 'needs_preview' : ($overview['problems'] !== [] && ! ($canOverride && $override) ? 'has_problems' : null))
        <div class="flex flex-wrap items-center justify-end gap-x-4 gap-y-2">
            @if ($blocked)
                <flux:text size="sm" id="apply-hint" class="me-auto">{{ __("study.plan.{$blocked}") }}</flux:text>
            @endif
            <div class="flex gap-2">
                <flux:button wire:click="preview" icon="eye">{{ __('study.plan.preview') }}</flux:button>
                <flux:button variant="primary" icon="play" wire:click="confirmApply" :disabled="$blocked !== null"
                    :aria-describedby="$blocked ? 'apply-hint' : null">{{ __('study.plan.apply') }}</flux:button>
            </div>
        </div>
    </flux:card>

    @if ($overview !== [])
        @if ($overview['problems'] !== [])
            <flux:callout class="mt-6" variant="danger" icon="exclamation-triangle" :heading="__('study.plan.problems')" data-problems>
                <x-slot:text>
                    <ul class="list-disc ps-5">
                        @foreach ($overview['problems'] as $problem)
                            <li>{{ $problem }}</li>
                        @endforeach
                    </ul>
                </x-slot:text>
            </flux:callout>
        @endif

        @foreach (\App\Services\Study\Planning\PlanPreview::tables($overview) as $table)
            @include('study.partials.table', ['table' => $table])
        @endforeach

        @if ($overview['runs']['total'] > 0)
            <flux:text class="mt-3">{{ __('study.plan.duplicates', ['count' => $overview['duplicate_full_names']]) }}</flux:text>
        @endif

        @foreach ($overview['prompts'] as $scenario => $prompt)
            <flux:card class="mt-6">
                <flux:heading>{{ __('study.plan.prompt', ['scenario' => $scenario]) }}</flux:heading>
                {{-- Long prompts scroll inside the card; tabindex lets the keyboard scroll it too. --}}
                <pre tabindex="0" class="mt-3 max-h-[32rem] overflow-y-auto whitespace-pre-wrap break-words rounded-lg bg-zinc-50 p-3 font-mono text-xs dark:bg-white/5">{{ $prompt }}</pre>
            </flux:card>
        @endforeach
    @endif
</section>

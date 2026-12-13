@use('App\Discussion\Values\CurveMode')
@use('App\Discussion\Values\ResultForm')
@use('App\Livewire\Statistics\GroupColor')

<div class="space-y-6">
    {{-- The question's title heads it, with the autosave state and the page's actions. --}}
    {{-- "Saved" shows only after a real save (the question-saved event) and fades after 3 s; nothing on open. --}}
    <div class="flex items-start gap-3" x-data="{ saved: false, timer: null }"
        x-init="$wire.on('question-saved', () => { saved = true; clearTimeout(timer); timer = setTimeout(() => saved = false, 3000) })">
        <flux:heading size="xl" level="2" @class(['min-w-0 flex-1 break-words', 'italic text-zinc-400! dark:text-zinc-500!' => $title === null])>{{ $title ?? __('questions.untitled') }}</flux:heading>

        @unless ($readOnly)
            <span wire:loading.remove wire:target="notes">
                <flux:text size="sm" class="flex shrink-0 items-center gap-1 pt-1.5" role="status" x-show="saved" x-cloak x-transition.opacity.duration.500ms>
                    <flux:icon.check variant="micro" />{{ __('questions.autosave.saved') }}
                </flux:text>
            </span>
            <flux:text size="sm" class="shrink-0 pt-1.5" wire:loading wire:target="notes">{{ __('questions.autosave.saving') }}</flux:text>
        @endunless

        <flux:dropdown position="bottom" align="end" class="shrink-0">
            <x-more-button size="sm" />
            <flux:menu>
                <x-statistics.export-item :question-id="$questionId" />
                @if ($mayManage)
                    <flux:menu.separator />
                    <flux:menu.item icon="pencil-square" wire:click="$parent.startRenaming({{ $questionId }})">{{ __('questions.actions.rename') }}</flux:menu.item>
                    @unless ($readOnly)
                        <flux:menu.item icon="document-duplicate" wire:click="$parent.duplicate({{ $questionId }})">{{ __('questions.actions.duplicate') }}</flux:menu.item>
                        @if ($mayShare)
                            <flux:menu.item icon="rectangle-stack" wire:click="$parent.saveAsTemplate({{ $questionId }})">{{ __('questions.actions.save_as_template') }}</flux:menu.item>
                        @endif
                    @endunless
                    <flux:menu.separator />
                    <flux:menu.item variant="danger" icon="trash" wire:click="$parent.confirmDelete({{ $questionId }})">{{ __('questions.actions.delete') }}</flux:menu.item>
                @endif
            </flux:menu>
        </flux:dropdown>
    </div>

    {{-- A template is only to look at; the way on is a copy. --}}
    @if ($readOnly)
        <flux:callout icon="eye" inline :text="__('questions.template.view_only_notice')">
            <x-slot:actions>
                <flux:button size="sm" variant="primary" icon="document-duplicate"
                    wire:click="$parent.copyTemplate({{ $questionId }}, $wire.definition.form, $wire.definition.curve)">
                    {{ __('questions.actions.copy_to_adjust') }}
                </flux:button>
            </x-slot:actions>
        </flux:callout>
    @endif

    {{-- The researcher's own words: what the question asks and what followed from it. --}}
    {{-- A template shows the same field, disabled: same place, same label, nothing to save. --}}
    <flux:textarea wire:model.live.debounce.750ms="notes" rows="3" resize="vertical" :disabled="$readOnly"
        :label="__('questions.notes.label')" :placeholder="$readOnly ? '' : __('questions.notes.placeholder')"
        @class(['disabled:opacity-100! disabled:cursor-default' => $readOnly]) />

    @if ($droppedTagValues > 0)
        <flux:callout variant="warning" icon="exclamation-triangle" :text="trans_choice('questions.result.dropped_tags', $droppedTagValues, ['count' => $droppedTagValues])" />
    @endif

    {{-- The question as one sentence. Each part is a button that opens a Flux menu; a template shows them disabled. --}}
    <flux:card size="sm" class="text-base">
        <div class="flex flex-wrap items-center gap-x-1.5 gap-y-2">
            <x-statistics.sentence-part>
                <x-statistics.chip :read-only="$readOnly" :label="$parts['metric']">
                    <flux:menu>
                        <flux:menu.radio.group wire:model.live="definition.metric">
                            @foreach ($this->metrics as $metric)
                                <flux:menu.radio :value="$metric->value">{{ $metric->label() }}</flux:menu.radio>
                            @endforeach
                        </flux:menu.radio.group>
                    </flux:menu>
                </x-statistics.chip>
            </x-statistics.sentence-part>

            @if ($parts['people'] !== null)
                <x-statistics.sentence-part :connector="__('questions.sentence.of')">
                    <x-statistics.chip :read-only="$readOnly" :label="$parts['people']" :muted="$current->people->isEveryone()">
                        <flux:menu keep-open>
                            <x-statistics.tag-checkbox-groups :categories="$this->personaCategories" :source="$this->sources['persona']" model="definition.people.tags" />

                            {{-- A menu radio group cannot go back to "any" (Flux reads '' as unset), cannot filter and takes one value; a searchable, clearable, multiple listbox does all three. Keys are stopped here so the menu's own type-ahead does not take them from the search field. --}}
                            <flux:menu.separator />
                            <div class="px-2 pb-1" x-on:keydown.stop>
                                <flux:select variant="listbox" size="sm" multiple searchable clearable wire:model.live="definition.people.expert_names" :label="__('questions.controls.expert_names')" :placeholder="__('questions.controls.any_expert')">
                                    @foreach ($this->expertNames as $expertName)
                                        <flux:select.option :value="$expertName" wire:key="expert-{{ $expertName }}">{{ $expertName }}</flux:select.option>
                                    @endforeach
                                </flux:select>
                            </div>
                        </flux:menu>
                    </x-statistics.chip>
                </x-statistics.sentence-part>
            @endif

            @if ($parts['aggregate'] !== null)
                <x-statistics.sentence-part>
                    <x-statistics.chip :read-only="$readOnly" :label="$parts['aggregate']" :muted="true">
                        <flux:menu>
                            <flux:menu.radio.group wire:model.live="definition.aggregate">
                                @foreach ($this->aggregates as $aggregate)
                                    <flux:menu.radio :value="$aggregate->value">{{ $aggregate->label() }}</flux:menu.radio>
                                @endforeach
                            </flux:menu.radio.group>
                        </flux:menu>
                    </x-statistics.chip>
                </x-statistics.sentence-part>
            @endif

            <x-statistics.sentence-part :connector="__('questions.sentence.in')">
                <x-statistics.chip :read-only="$readOnly" :label="$parts['projects']" :muted="$current->projects->isEmpty()">
                    <flux:menu keep-open>
                        {{-- One native submenu per kind, so the menu stays a short list of what can be filtered. --}}
                        <x-statistics.tag-checkbox-groups :categories="$this->projectCategories" :source="$this->sources['project']" model="definition.projects.tags" submenu />

                        <flux:menu.submenu :heading="$this->sources['run']->named(__('questions.controls.pipelines'))">
                            <flux:menu.checkbox.group wire:model.live="definition.projects.pipelines">
                                @foreach ($this->pipelines as $pipelineName => $label)
                                    <flux:menu.checkbox :value="$pipelineName" keep-open>{{ $label }}</flux:menu.checkbox>
                                @endforeach
                            </flux:menu.checkbox.group>
                        </flux:menu.submenu>

                        {{-- By provider: the same model name can sit behind two of them. --}}
                        <flux:menu.submenu :heading="$this->sources['run']->named(__('questions.controls.models'))">
                            <flux:menu.checkbox.group wire:model.live="definition.projects.models">
                                @foreach ($this->modelsByProvider as $providerLabel => $models)
                                    <flux:menu.group :heading="$providerLabel" wire:key="models-{{ $providerLabel }}">
                                        @foreach ($models as $key => $label)
                                            <flux:menu.checkbox :value="$key" keep-open>{{ $label }}</flux:menu.checkbox>
                                        @endforeach
                                    </flux:menu.group>
                                @endforeach
                            </flux:menu.checkbox.group>
                        </flux:menu.submenu>

                        @if ($this->groups->isNotEmpty())
                            <flux:menu.submenu :heading="$this->sources['group']->named(__('questions.controls.groups'))">
                                <flux:menu.checkbox.group wire:model.live="definition.projects.groups">
                                    @foreach ($this->groups as $groupId => $groupName)
                                        <flux:menu.checkbox :value="(string) $groupId" keep-open wire:key="group-{{ $groupId }}">{{ $groupName }}</flux:menu.checkbox>
                                    @endforeach
                                </flux:menu.checkbox.group>
                            </flux:menu.submenu>
                        @endif
                    </flux:menu>
                </x-statistics.chip>
            </x-statistics.sentence-part>

            {{-- Menus cannot hold input fields, so the window is the one part that opens a popover. --}}
            <x-statistics.sentence-part>
                <x-statistics.chip :read-only="$readOnly" :label="$parts['turns']" :muted="$current->turns->isWholeRun() && ! ($result?->cappedByShortestRun ?? false)">
                    <flux:popover class="w-80 max-w-[calc(100vw-2rem)] space-y-3" x-on:toggle="if ($event.newState === 'open') $nextTick(() => $el.querySelector('input')?.focus())">
                        <div class="grid grid-cols-2 gap-3">
                            {{-- Empty fields are not "nothing": the placeholders show the window the answer is read over. A bound beyond the shortest run is allowed and cut with a warning. --}}
                            <flux:input type="number" min="1" wire:model.live.debounce.500ms="definition.turns.from" :label="__('questions.controls.turn_from')" :placeholder="$result?->turns->from" />
                            <flux:input type="number" min="1" wire:model.live.debounce.500ms="definition.turns.to" :label="__('questions.controls.turn_to')" :placeholder="$result?->turns->to" />
                        </div>
                        <flux:text size="sm">{{ __('questions.controls.turns_empty_hint') }}</flux:text>
                        <div class="flex justify-end">
                            <flux:button size="sm" variant="ghost" wire:click="resetTurns" :disabled="$current->turns->isWholeRun()">{{ __('questions.controls.turns_reset') }}</flux:button>
                        </div>
                    </flux:popover>
                </x-statistics.chip>
            </x-statistics.sentence-part>

            <x-statistics.sentence-part :connector="__('questions.sentence.compared_by')">
                <x-statistics.chip :read-only="$readOnly" :label="$parts['compare_by'] ?? __('questions.sentence.nothing')" :muted="$parts['compare_by'] === null">
                    <flux:menu>
                        <flux:menu.radio.group wire:model.live="definition.compare_by">
                            <flux:menu.radio value="">{{ __('questions.controls.none') }}</flux:menu.radio>
                            @foreach ($this->compareOptions as $key => $label)
                                <flux:menu.radio :value="$key" wire:key="compare-{{ $key }}">{{ $label }}</flux:menu.radio>
                            @endforeach
                        </flux:menu.radio.group>
                        {{-- The group the others are measured against: it comes first, and the delta is the other group minus it. --}}
                        @if ($this->baselineOptions !== [])
                            <flux:menu.separator />
                            <flux:menu.group :heading="__('questions.controls.baseline')">
                                <flux:menu.radio.group wire:model.live="baselineChoice">
                                    @foreach ($this->baselineOptions as $value => $label)
                                        <flux:menu.radio :value="(string) $value" wire:key="baseline-{{ $value }}">{{ $label }}</flux:menu.radio>
                                    @endforeach
                                </flux:menu.radio.group>
                            </flux:menu.group>
                        @endif
                        @if ($current->metric->isRunLevel())
                            <flux:menu.separator />
                            <flux:text size="sm" class="px-2 py-1">{{ __('questions.controls.gini_hint') }}</flux:text>
                        @endif
                    </flux:menu>
                </x-statistics.chip>
            </x-statistics.sentence-part>

            <x-statistics.sentence-part :connector="__('questions.sentence.split_by')">
                <x-statistics.chip :read-only="$readOnly" :label="$parts['split_by'] ?? __('questions.sentence.nothing')" :muted="$parts['split_by'] === null">
                    <flux:menu keep-open>
                        {{-- Up to MAX_SPLITS: once two are ticked the others are disabled. Unticking all splits nothing. --}}
                        <flux:menu.checkbox.group wire:model.live="definition.split_by">
                            @foreach ($this->splitOptions as $key => $label)
                                <flux:menu.checkbox :value="$key" wire:key="split-{{ $key }}" :disabled="isset($this->lockedSplits[$key])">{{ $label }}</flux:menu.checkbox>
                            @endforeach
                        </flux:menu.checkbox.group>
                        <flux:menu.separator />
                        <flux:text size="sm" class="px-2 py-1">{{ __('questions.controls.split_hint') }}</flux:text>
                    </flux:menu>
                </x-statistics.chip>
            </x-statistics.sentence-part>
        </div>

    </flux:card>

    {{-- A window cut to the shortest run says so right under the builder, as a warning (the number only, never the run's name). --}}
    @if ($capNote !== null)
        <flux:callout variant="warning" icon="exclamation-triangle" data-turns-capped>
            <flux:callout.text>{{ $capNote }}</flux:callout.text>
        </flux:callout>
    @endif

    {{-- The answer's form, centred above the answer. --}}
    <div class="flex justify-center">
        <div class="flex flex-wrap items-center justify-center gap-2">
            @if ($current->form === ResultForm::Trajectory)
                <flux:radio.group wire:model.live="definition.curve" variant="segmented" size="sm">
                    @foreach (CurveMode::cases() as $mode)
                        <x-segmented-option :value="$mode->value" :label="$mode->label()"
                            :tooltip="trans_choice('statistics.trajectory.'.$mode->value.'_tooltip', $this->rollingWindow, ['count' => $this->rollingWindow])" />
                    @endforeach
                </flux:radio.group>
            @endif

            <flux:radio.group wire:model.live="definition.form" variant="segmented" size="sm">
                @foreach ($this->forms as $form)
                    <x-segmented-option :value="$form->value" :label="$form->label()" :tooltip="__('questions.form_hints.'.$form->value)" :disabled="! $current->supports($form)" />
                @endforeach
            </flux:radio.group>
        </div>
    </div>

    {{-- The answer comes from the queue (EvaluateQuestion): a change marks it stale, the button asks for a new one, the page polls until it is there. --}}
    <div class="flex flex-wrap items-center justify-between gap-2" data-evaluation @if ($pending) wire:poll.3s @endif>
        <flux:text size="sm">
            @if ($pending)
                {{ __('questions.evaluation.pending') }}
            @elseif ($stale)
                {{ __('questions.evaluation.stale') }}
            @elseif ($answeredAt !== null)
                {{ __('questions.evaluation.at', ['time' => $answeredAt->format('d.m.Y H:i')]) }}
            @endif
        </flux:text>
        <flux:button size="sm" :variant="$stale ? 'primary' : 'ghost'" icon="arrow-path" wire:click="evaluate" :disabled="$pending">{{ __('questions.evaluation.button') }}</flux:button>
    </div>

    {{-- A stale answer stays, dimmed, until the new one is there: never a skeleton over content. --}}
    <div @class(['space-y-6', 'opacity-60' => $stale || $pending]) wire:loading.delay.class="opacity-60" wire:target="definition,baselineChoice,resetTurns,evaluate">
        @if ($result === null)
            <x-empty-state icon="chart-bar">{{ __('questions.evaluation.pending') }}</x-empty-state>
        @elseif ($result->isEmpty())
            <x-empty-state icon="chart-bar">{{ __('questions.result.empty') }}</x-empty-state>
        @else
            {{-- Legend: one colour per group, the same in every panel. --}}
            @if (count($result->groups) > 1)
                <div class="flex flex-wrap gap-x-4 gap-y-1">
                    @foreach ($result->groups as $key => $label)
                        <flux:chart.legend :label="$label" class="p-0!" wire:key="legend-{{ $key }}">
                            <flux:chart.legend.indicator style="background-color: var(--color-{{ GroupColor::at($loop->index) }})" />
                        </flux:chart.legend>
                    @endforeach
                </div>
            @endif

            @switch($answered->form)
                @case(ResultForm::Composition)
                    <x-statistics.composition-bars :result="$result" :metric="$answered->metric" />
                    @break
                @case(ResultForm::Trajectory)
                    <x-statistics.curve-panels :result="$result" />
                    @if ($answered->curve === CurveMode::Rolling)
                        <flux:text size="sm">{{ trans_choice('statistics.trajectory.rolling_hint', $this->rollingWindow, ['count' => $this->rollingWindow]) }}</flux:text>
                    @endif
                    @break
                @default
                    <x-statistics.point-panels :result="$result" :metric="$answered->metric" />
            @endswitch

            <x-statistics.run-table :result="$result" :metric="$answered->metric" />
        @endif
    </div>
</div>

<x-settings.layout :heading="__('tags.heading')" :subheading="__('tags.subheading')" wide>
    <flux:callout icon="information-circle" class="mb-6">
        <flux:callout.text>
            <x-link-sentence key="tags.help" :href="route('settings.attributes')" :label="__('attributes.heading')" />
        </flux:callout.text>
    </flux:callout>

    {{-- Tabs, because this navigates between two lists. --}}
    <flux:tab.group class="mb-6">
        <flux:tabs wire:model.live="scope">
            @foreach ($scopes as $option)
                <flux:tab :name="$option->value">{{ $option->label() }}</flux:tab>
            @endforeach
        </flux:tabs>
    </flux:tab.group>

    <div wire:loading.delay.class="opacity-60" wire:target="scope">
    @if ($categories->isEmpty())
        <x-empty-state icon="tag">{{ __('tags.empty') }}</x-empty-state>
    @endif

    @php($locked = $this->locked())
    {{-- Categories and their values sort separately; Move up/down in the row menu is the keyboard way. --}}
    <div class="space-y-4" @unless ($locked) wire:sort="sortCategory" @endunless>
        @foreach ($categories as $category)
            <flux:card size="sm" wire:key="tag-category-{{ $category->id }}" wire:sort:item="{{ $category->id }}">
                <div class="group/category flex items-center gap-2">
                    <span @unless ($locked) wire:sort:handle @endunless @class(['text-zinc-400 transition-opacity', 'cursor-grab opacity-0 group-hover/category:opacity-100' => ! $locked, 'cursor-not-allowed opacity-40' => $locked]) title="{{ __('tags.actions.drag') }}">
                        <flux:icon.bars-2 variant="micro" />
                    </span>

                    @if ($renamingCategoryId === $category->id)
                        <form wire:submit="saveCategoryName" class="flex flex-1 items-start gap-2">
                            <flux:input wire:model="renameTo" size="sm" autofocus wire:keydown.escape="cancelRenaming" class="flex-1" />
                            <flux:button type="submit" size="sm" variant="primary">{{ __('common.actions.save') }}</flux:button>
                            <flux:button size="sm" variant="ghost" wire:click="cancelRenaming">{{ __('common.actions.cancel') }}</flux:button>
                        </form>
                    @else
                        <span class="flex-1 font-medium text-zinc-800 dark:text-white">{{ $category->label() }}</span>

                        <x-tags.row-menu
                            :label="__('tags.actions.category_menu')"
                            :disabled="$locked"
                            :rename="'startRenamingCategory('.$category->id.')'"
                            :delete="'confirmDeleteCategory('.$category->id.')'"
                        :move="'moveCategory('.$category->id.', %d)'"
                        :first="$loop->first"
                        :last="$loop->last"
                        />
                    @endif
                </div>

                <ul class="mt-2 divide-y divide-zinc-100 ps-6 dark:divide-white/10" @unless ($locked) wire:sort="sortValue" @endunless>
                    @foreach ($category->values as $value)
                        <li class="group/value flex min-h-9 items-center gap-2 py-1" wire:key="tag-value-{{ $value->id }}" wire:sort:item="{{ $value->id }}">
                            <span @unless ($locked) wire:sort:handle @endunless @class(['text-zinc-400 transition-opacity', 'cursor-grab opacity-0 group-hover/value:opacity-100' => ! $locked, 'cursor-not-allowed opacity-40' => $locked]) title="{{ __('tags.actions.drag') }}">
                                <flux:icon.bars-2 variant="micro" />
                            </span>

                            @if ($renamingValueId === $value->id)
                                <form wire:submit="saveValueName" class="flex flex-1 items-start gap-2">
                                    <flux:input wire:model="renameTo" size="sm" autofocus wire:keydown.escape="cancelRenaming" class="flex-1" />
                                    <flux:button type="submit" size="sm" variant="primary">{{ __('common.actions.save') }}</flux:button>
                                    <flux:button size="sm" variant="ghost" wire:click="cancelRenaming">{{ __('common.actions.cancel') }}</flux:button>
                                </form>
                            @else
                                <span class="flex-1 text-sm text-zinc-800 dark:text-white">{{ $value->name }}</span>

                                <flux:text size="sm" class="tabular-nums">
                                    {{ trans_choice("tags.usage.{$category->scope->value}", $value->assignments_count, ['count' => $value->assignments_count]) }}
                                </flux:text>

                                <x-tags.row-menu
                                    :label="__('tags.actions.value_menu')"
                                    :disabled="$locked"
                                    :rename="'startRenamingValue('.$value->id.')'"
                                    :delete="'confirmDeleteValue('.$value->id.')'"
                                    :move="'moveValue('.$value->id.', %d)'"
                                    :first="$loop->first"
                                    :last="$loop->last"
                                />
                            @endif
                        </li>
                    @endforeach
                </ul>

                <x-tags.add-form
                    class="mt-2 ps-6"
                    :submit="'createValue('.$category->id.')'"
                    :model="'newValueNames.'.$category->id"
                    :open="$errors->has('newValueNames.'.$category->id)"
                    :disabled="$locked"
                    :button="__('tags.actions.add_value')"
                    :placeholder="__('tags.placeholders.new_value')"
                />
            </flux:card>
        @endforeach
    </div>
    </div>

    <x-tags.add-form
        class="mt-4"
        :submit="'createCategory'"
        :model="'newCategoryName'"
        :open="$errors->has('newCategoryName')"
        :disabled="$locked"
        :button="__('tags.actions.add_category')"
        :placeholder="__('tags.placeholders.new_category')"
    />
</x-settings.layout>

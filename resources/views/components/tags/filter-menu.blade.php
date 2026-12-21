@props([
    'categories',
    'activeCount' => 0,
    'mergeDescription' => '',
    'cutDescription' => '',
])

{{-- Tag filter menu (host uses FiltersByTags). keep-open plus fixed wire:keys keep it open while Livewire re-renders. --}}
<flux:menu keep-open wire:key="tag-filter-menu" {{ $attributes }}>
    {{-- Each mode explains itself in its tooltip. The values are the TagFilterMode cases. --}}
    <flux:menu.radio.group wire:model.live="tagFilterMode">
        <flux:menu.radio :value="\App\Discussion\Values\TagFilterMode::Merge->value" :title="$mergeDescription">{{ __('tags.filter.modes.merge.label') }}</flux:menu.radio>
        <flux:menu.radio :value="\App\Discussion\Values\TagFilterMode::Cut->value" :title="$cutDescription">{{ __('tags.filter.modes.cut.label') }}</flux:menu.radio>
    </flux:menu.radio.group>

    {{-- One group over every category: Flux's checkbox group collects every
         menu checkbox below it, headings and separators in between or not, so
         all values write the one flat $tagFilter list. --}}
    <flux:menu.checkbox.group wire:model.live="tagFilter">
        @foreach ($categories as $category)
            <flux:menu.separator />
            <flux:menu.heading>{{ $category->label() }}</flux:menu.heading>

            @foreach ($category->values as $value)
                <flux:menu.checkbox :value="(string) $value->id" wire:key="tag-filter-{{ $value->id }}">{{ $value->name }}</flux:menu.checkbox>
            @endforeach
        @endforeach
    </flux:menu.checkbox.group>

    <flux:menu.separator />

    <flux:menu.item icon="x-mark" wire:click="clearTagFilter" :disabled="$activeCount === 0">{{ __('tags.filter.clear_label') }}</flux:menu.item>
</flux:menu>

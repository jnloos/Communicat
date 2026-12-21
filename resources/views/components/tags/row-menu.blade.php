@props([
    'label',  {{-- aria-label of the "…" button --}}
    'rename', {{-- Livewire call for the rename item, e.g. "startRenamingValue(3)" --}}
    'delete', {{-- Livewire call for the delete item; it asks first --}}
    'move',   {{-- Livewire call with %d for the steps, e.g. "moveValue(3, %d)": reordering without dragging --}}
    'first' => false,
    'last' => false,
    'disabled' => false, {{-- the study locks the UI: the trigger stays, but nothing opens --}}
])

{{-- Row menu in Settings → Tags: rename, move up/down (WCAG 2.5.7), delete. --}}
<flux:dropdown position="bottom" align="end">
    <x-more-button :label="$label" :disabled="$disabled" data-row-menu />

    <flux:menu>
        <flux:menu.item icon="pencil-square" wire:click="{{ $rename }}">{{ __('tags.actions.rename') }}</flux:menu.item>
        <flux:menu.separator />
        <x-move-items :action="$move" :first="$first" :last="$last" />
        <flux:menu.separator />
        <flux:menu.item variant="danger" icon="trash" wire:click="{{ $delete }}">{{ __('tags.actions.delete') }}</flux:menu.item>
    </flux:menu>
</flux:dropdown>

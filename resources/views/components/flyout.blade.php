@props([
    'name',
    'width',        {{-- the panel's width from md up, any CSS length: "32rem", "720px" --}}
    'flex' => true, {{-- a flex column, so an x-modal-footer drops to the floor and a flex-1 body scrolls --}}
    'guard' => false, {{-- ask before Escape, a click outside or the X drop unsaved changes (see x-unsaved-guard) --}}
])

{{-- Full-height right panel; its padding pairs with x-modal-footer padding="flyout". Width is a CSS variable because Tailwind cannot build classes from props. --}}
{{-- Guarded: Escape, outside click and our own X all go through $store.unsaved. --}}
@php
    $guardAttributes = $guard
        ? ['x-on:cancel' => '$store.unsaved.request('.json_encode($name).', $event)']
        : [];
@endphp
<flux:modal :name="$name" variant="flyout" :closable="! $guard" style="--flyout-width: {{ $width }}"
    {{ $attributes->class(['w-full p-5! sm:p-8! md:w-(--flyout-width)', 'flex flex-col' => $flex])->merge($guardAttributes) }}>
    {{ $slot }}

    @if ($guard)
        <div class="absolute top-0 end-0 mt-4 me-4">
            <flux:button variant="ghost" icon="x-mark" size="sm" :aria-label="__('common.actions.close')"
                class="text-zinc-400! hover:text-zinc-800! dark:text-zinc-500! dark:hover:text-white!"
                x-on:click="$store.unsaved.request({{ json_encode($name) }})" />
        </div>
    @endif
</flux:modal>

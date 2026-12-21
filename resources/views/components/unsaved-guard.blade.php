@props([
    'modal', {{-- the flyout's name --}}
    'fields', {{-- Livewire property names (dot paths allowed) whose values count as the form --}}
])

{{-- Baseline of the listed wire fields on open; $store.unsaved marks the form dirty when they differ. Place inside the flyout. --}}
<div
    hidden
    x-data
    x-on:modal-show.document="
        if ($event.detail.name === @js($modal)) {
            $nextTick(() => $store.unsaved.track(@js($modal), () => @js($fields).map((field) => $wire.$get(field))));
        }
    "
></div>

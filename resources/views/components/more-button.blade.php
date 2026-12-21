@props([
    'label' => null, {{-- aria-label; defaults to "More actions" --}}
    'size' => 'xs',
])

{{-- The "…" trigger of every overflow menu, muted until hovered. Put it first in a flux:dropdown. --}}
<flux:button
    variant="ghost"
    :size="$size"
    icon="ellipsis-horizontal"
    :aria-label="$label ?? __('common.actions.more')"
    {{ $attributes->class('text-zinc-400! hover:text-zinc-800! dark:text-zinc-500! dark:hover:text-white!') }}
/>

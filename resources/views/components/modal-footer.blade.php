@props([
    // 'flyout' inside x-flyout (whose p-5!/sm:p-8! it cancels), 'dialog' for
    // the centred ones, which keep Flux's own p-6.
    'padding' => 'flyout',
])

@php
    // A footer has to sit flush against the modal's edge, so it cancels the
    // modal's padding with negative margins and brings its own back.
    $edges = $padding === 'dialog'
        ? '-mx-6 -mb-6 px-6 py-4'
        : '-mx-5 -mb-5 px-5 py-4 sm:-mx-8 sm:-mb-8 sm:px-8';
@endphp

{{-- The closing band of every modal: cancel and confirm only; object actions go in the header menu. mt-auto drops it to the bottom in a flex column. --}}
<div {{ $attributes->class([
    'mt-auto flex flex-col gap-2 border-t border-zinc-200 bg-zinc-50',
    'sm:flex-row sm:items-center sm:justify-end',
    'dark:border-zinc-700 dark:bg-zinc-800/50',
    $edges,
]) }}>
    {{ $slot }}
</div>

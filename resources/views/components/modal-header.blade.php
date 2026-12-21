@props([
    'heading',
    'subheading' => null,
])

{{-- Modal title plus object actions, placed one button left of Flux's close button (me-12). --}}
<div {{ $attributes->class([isset($actions) ? 'pe-20' : 'pe-8']) }}>
    <div class="space-y-1">
        <flux:heading size="lg">{{ $heading }}</flux:heading>

        @if ($subheading)
            <flux:text size="sm">{{ $subheading }}</flux:text>
        @endif
    </div>

    @isset($actions)
        <div class="absolute top-0 end-0 mt-4 me-12">
            {{ $actions }}
        </div>
    @endisset
</div>

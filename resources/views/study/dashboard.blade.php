{{-- Thesis study, see docs/study.md. The standard dashboard; a study's own view includes the partials it wants.
     Order: state banner, numbers, quiet strip, then control beside events/details, then progress per batch and cell. --}}
<section class="w-full" wire:poll.30s data-dashboard="standard">
    @include('study.partials.header')
    @include('study.partials.callouts')
    @include('study.partials.totals')
    @include('study.partials.strip')

    <div class="mt-6 grid items-start gap-6 lg:grid-cols-3">
        <div class="space-y-6 lg:order-2 lg:col-span-1">
            @include('study.partials.control')
        </div>
        <div class="space-y-6 lg:order-1 lg:col-span-2">
            @include('study.partials.events')
            @include('study.partials.current')
            @include('study.partials.issues')
        </div>
    </div>

    @include('study.partials.batches')

    @if ($panels !== null)
        @include($panels)
    @endif
</section>

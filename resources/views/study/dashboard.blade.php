{{-- Thesis study, see docs/study.md. The standard dashboard; a study's own view includes the partials it wants. --}}
<section class="w-full" wire:poll.30s data-dashboard="standard">
    @include('study.partials.header')
    @include('study.partials.callouts')
    @include('study.partials.control')
    @include('study.partials.totals')
    @include('study.partials.batches')

    @if ($panels !== null)
        @include($panels)
    @endif

    @include('study.partials.current')
    @include('study.partials.issues')
    @include('study.partials.host')
    @include('study.partials.events')
</section>

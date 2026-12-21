{{-- One banner for the state of the study: a pause, else standstill / no signal / idle / running (see StandardDashboard::banner()). --}}
<div class="mt-6 space-y-3">
    @if ($notice !== null)
        <flux:callout icon="information-circle" data-notice :variant="$noticeVariant" :text="$notice" />
    @endif

    @if ($snapshot->paused)
        <flux:callout icon="pause-circle" data-pause-callout variant="warning"
            :heading="__('study.progress.paused_heading')"
            :text="__('study.progress.paused')" />
    @else
        {{-- data-running stays on every state that is not a pause or a standstill. --}}
        @if ($banner['state'] === 'stale')
            <flux:callout :icon="$banner['icon']" variant="danger" data-state="stale" data-stale :heading="$banner['heading']" :text="$banner['text']" />
        @else
            <flux:callout :icon="$banner['icon']" :variant="$banner['variant'] ?? 'secondary'" data-state="{{ $banner['state'] }}" data-running :heading="$banner['heading']" :text="$banner['text']" />
        @endif
    @endif
</div>

{{-- Thesis study, see docs/study.md. --}}
@if ($notice !== null)
    <flux:callout class="mt-6" icon="information-circle" data-notice :variant="$noticeVariant" :text="$notice" />
@endif

@if ($snapshot->paused)
    <flux:callout class="mt-6" icon="pause-circle" data-pause-callout variant="warning"
        :heading="__('study.progress.paused_heading')"
        :text="__('study.progress.paused')" />
@endif

{{-- The running callout is the paused one's counterpart; a standstill replaces it. --}}
@if ($snapshot->standstill())
    <flux:callout class="mt-6" variant="danger" icon="exclamation-triangle" data-stale
        :heading="__('study.progress.stale_heading')"
        :text="__('study.progress.stale', ['minutes' => config('study.stale_after_minutes')])" />
@elseif (! $snapshot->paused)
    <flux:callout class="mt-6" variant="success" icon="play-circle" data-running
        :heading="__('study.progress.running_heading')"
        :text="$snapshot->remaining() > 0
            ? __('study.progress.running', ['turns' => $snapshot->remaining()])
            : __('study.progress.running_idle')" />
@endif

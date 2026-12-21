{{-- Host line: quiet text, a warning only under study.watch.min_free_gb. --}}
@if ($snapshot->diskLow())
    <span class="inline-flex items-center gap-1 font-medium text-red-700 dark:text-red-400" data-host data-disk>
        <flux:icon.exclamation-triangle variant="micro" />
        {{ __('study.progress.host_low', ['free' => \App\Support\FileSize::human((int) $snapshot->freeBytes), 'min' => config('study.watch.min_free_gb')]) }}
    </span>
@else
    <span data-host data-disk>{{ $snapshot->freeBytes === null ? '–' : __('study.progress.host_free', ['free' => \App\Support\FileSize::human($snapshot->freeBytes)]) }}</span>
@endif

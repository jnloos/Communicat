{{-- Thesis study, see docs/study.md. --}}
<div class="mt-6 grid grid-cols-1 gap-3" data-host>
    <flux:card size="sm" data-disk>
        <flux:text size="sm">{{ __('study.progress.disk_free') }}</flux:text>
        <flux:heading size="lg" class="tabular-nums {{ $snapshot->diskLow() ? 'text-red-600 dark:text-red-400' : '' }}">{{ $snapshot->freeBytes === null ? '–' : \App\Support\FileSize::human($snapshot->freeBytes) }}</flux:heading>
    </flux:card>
</div>

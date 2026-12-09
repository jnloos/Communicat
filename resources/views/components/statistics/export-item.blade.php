@props(['questionId'])

{{-- The runs' raw data as CSV; the same entry in the list's and the editor's "…" menu. --}}
<flux:menu.item icon="arrow-down-tray" href="{{ route('statistics.export', $questionId) }}">
    <span class="flex flex-col">
        <span>{{ __('questions.actions.export_raw') }}</span>
        <span class="text-xs font-normal text-zinc-500 dark:text-zinc-400">{{ __('questions.actions.export_raw_hint') }}</span>
        @if (\App\Services\StudyExport\StudyExport::integrityWarning() !== null)
            <span class="text-xs font-normal text-amber-600 dark:text-amber-400" data-integrity-warning>{{ __('questions.actions.export_integrity_warning') }}</span>
        @endif
    </span>
</flux:menu.item>

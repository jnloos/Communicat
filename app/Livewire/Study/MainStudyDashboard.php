<?php

namespace App\Livewire\Study;

use App\Services\Study\Progress\StudySnapshot;
use App\Services\Study\Studies\Main\MainOverview;
use App\Services\Study\Studies\Main\MainProgress;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Thesis study, see docs/study.md.
 *
 * The dashboard of the main study (and Mini): the standard one plus the focus x duo grid per pipeline and the focus
 * persona's turn share per attribute level.
 */
class MainStudyDashboard extends StandardDashboard
{
    /** The interim overview of the finished runs (MainOverview) as a CSV download. */
    public function downloadOverview(MainOverview $overview): StreamedResponse
    {
        $csv = $overview->csv($this->study);

        return response()->streamDownload(fn () => print $csv, "uebersicht-{$this->study}-".now()->format('Y-m-d').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    protected function report(StudySnapshot $snapshot): array
    {
        return [...parent::report($snapshot), ...app(MainProgress::class)->read($snapshot->progress['runs'])];
    }

    protected function panels(): ?string
    {
        return 'study.main.panels';
    }
}

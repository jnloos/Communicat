<?php

namespace App\Livewire\Study;

use App\Services\Study\Control\OpenBatches;
use App\Services\Study\Control\QueuedRuns;
use App\Services\Study\Progress\StudySnapshot;
use App\Services\Study\Studies\Main\MainOverview;
use App\Services\Study\Studies\Main\MainProgress;
use App\Services\Study\Studies\Studies;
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

    /** Skips a batch whose open runs are all queued already (a parked straggler), or it would block the next scenario. */
    protected function nextBatch(): ?array
    {
        $first = $next = parent::nextBatch();
        $queued = app(QueuedRuns::class)->ids();

        while ($next !== null && array_diff($next[1], array_keys($queued)) === []) {
            $next = app(OpenBatches::class)->next($this->study, after: $next[0]);
        }

        return $next ?? $first;
    }

    /** The study halts after MainStudy::scenariosPerStart() scenarios. */
    protected function feedBatches(string $first): ?array
    {
        $study = Studies::find($this->study);
        $position = array_search($first, $study->batches(), true);

        return $position === false ? [$first] : array_slice($study->batches(), $position, $study->scenariosPerStart());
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

<?php

namespace App\Livewire\Study;

use App\Services\Study\Progress\StudySnapshot;
use App\Services\Study\Studies\Main\MainProgress;

/**
 * Thesis study, see docs/study.md.
 *
 * The dashboard of the main study (and Mini): the standard one plus the focus x duo grid per pipeline and the focus
 * persona's turn share per attribute level.
 */
class MainStudyDashboard extends StandardDashboard
{
    protected function report(StudySnapshot $snapshot): array
    {
        return [...parent::report($snapshot), ...app(MainProgress::class)->read($snapshot->progress['runs'])];
    }

    protected function panels(): ?string
    {
        return 'study.main.panels';
    }
}

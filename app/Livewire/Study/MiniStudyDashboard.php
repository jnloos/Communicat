<?php

namespace App\Livewire\Study;

use App\Services\Study\Progress\StudySnapshot;

/**
 * Thesis study, see docs/study.md.
 *
 * The mini study's dashboard: the main one, but the share table compares status only, because mini varies S alone
 * and its G and E levels are fixed.
 */
class MiniStudyDashboard extends MainStudyDashboard
{
    private const VARIED = ['S'];

    protected function report(StudySnapshot $snapshot): array
    {
        $report = parent::report($snapshot);
        $report['shares'] = array_map(
            fn (array $byWho) => array_map(fn (array $byAttribute) => array_intersect_key($byAttribute, array_flip(self::VARIED)), $byWho),
            $report['shares'],
        );

        return $report;
    }
}

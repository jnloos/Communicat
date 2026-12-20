<?php

namespace App\Services\Study\Planning;

use App\Services\Study\Studies\Run;
use App\Services\Study\Studies\Study;

/**
 * Thesis study, see docs/study.md.
 *
 * The one place that concatenates Study::plan() over batches.
 */
final class BatchPlans
{
    /**
     * @param  list<string>  $batches
     * @return list<Run> the runs of these batches, in the order given
     */
    public static function of(Study $study, array $batches): array
    {
        $runs = [];
        foreach ($batches as $batch) {
            array_push($runs, ...$study->plan($batch));
        }

        return $runs;
    }

    /** @return list<Run> the runs of every batch up to and including $last */
    public static function upTo(Study $study, string $last): array
    {
        $batches = $study->batches();
        $position = array_search($last, $batches, true);

        return self::of($study, $position === false ? [] : array_slice($batches, 0, $position + 1));
    }
}

<?php

namespace App\Services\Study\Planning;

use App\Services\Study\Studies\Run;
use App\Services\Study\Studies\Study;

/**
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
}

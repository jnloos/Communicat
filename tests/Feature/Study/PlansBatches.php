<?php

namespace Tests\Feature\Study;

use App\Services\Study\Planning\BatchPlans;
use App\Services\Study\Studies\Run;
use App\Services\Study\Studies\Study;

/** The runs of a range of batches, for tests that think in "scenarios 1 to 6". */
final class PlansBatches
{
    /**
     * @param  int  $from  1-based position in Study::batches()
     * @param  int  $to  inclusive
     * @return list<Run>
     */
    public static function range(Study $study, int $from, int $to): array
    {
        return BatchPlans::of($study, array_slice($study->batches(), $from - 1, $to - $from + 1));
    }
}

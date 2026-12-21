<?php

namespace App\Services\Study\Planning;

use App\Services\Study\Studies\Run;
use App\Services\Study\Studies\Study;

/**
 * Requested batches of a study with their runs and every reason to refuse them. apply() accepts it only when problems
 * is empty.
 */
final class PreparedPlan
{
    /**
     * @param  list<string>  $batches
     * @param  list<Run>  $plans  empty when the batches are unusable
     * @param  list<string>  $problems
     */
    public function __construct(
        public readonly Study $study,
        public readonly array $batches,
        public readonly array $plans,
        public readonly array $problems,
    ) {}

    public function isAcceptable(): bool
    {
        return $this->problems === [];
    }
}

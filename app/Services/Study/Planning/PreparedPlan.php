<?php

namespace App\Services\Study\Planning;

use App\Services\Study\Studies\Run;
use App\Services\Study\Studies\Study;

/**
 * Thesis study, see docs/study.md.
 *
 * Some batches of a study as asked for, with its plan and every reason it
 * would be refused (spec 1.2, 3). What the preview shows and what apply() accepts
 * only when the list is empty.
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

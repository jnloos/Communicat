<?php

namespace App\Services\Study\Planning;

/**
 * Thesis study, see docs/study.md.
 *
 * A scenario range of a manifest as asked for, with its plan and every reason it
 * would be refused (spec 1.2, 3). What the preview shows and what apply() accepts
 * only when the list is empty.
 */
final class PreparedPlan
{
    /**
     * @param  list<RunPlan>  $plans  empty when the manifest or the range is unusable
     * @param  list<string>  $problems
     */
    public function __construct(
        public readonly ?Manifest $manifest,
        public readonly int $from,
        public readonly int $to,
        public readonly array $plans,
        public readonly array $problems,
    ) {}

    public function isAcceptable(): bool
    {
        return $this->problems === [];
    }
}

<?php

namespace App\Services\Study\Control;

/** What ContinueRuns did per project id: counts and run ids only. */
final readonly class ContinueReport
{
    public const CONTINUED = 'continued';

    public const NOT_GIVEN_UP = 'not_given_up';

    public const FINISHED = 'finished';

    public const NO_BUDGET = 'no_budget';

    /**
     * @param  array<int, string>  $outcomes  project id => one of the constants
     * @param  array<int, int>  $turns  project id => spoken turns (continued runs)
     * @param  list<int>  $alreadyQueued  continued runs whose chain was already queued or running
     */
    public function __construct(public array $outcomes, public array $turns, public array $alreadyQueued) {}

    public function count(string $outcome): int
    {
        return count(array_filter($this->outcomes, fn (string $of) => $of === $outcome));
    }
}

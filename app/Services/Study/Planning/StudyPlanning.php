<?php

namespace App\Services\Study\Planning;

use App\Models\User;
use App\Services\Study\Studies\Study;
use RuntimeException;

/**
 * Thesis study, see docs/study.md.
 *
 * The one entry for study:plan: prepare() → preview() → apply().
 */
final class StudyPlanning
{
    public function __construct(
        private readonly PlanWriter $writer,
        private readonly PlanPreview $preview,
    ) {}

    public function prepare(Study $study, int $from, int $to): PreparedPlan
    {
        $count = $study->scenarioCount();

        if ($from < 1 || $from > $to || $to > $count) {
            return new PreparedPlan($study, $from, $to, [], ["Scenarios {$from} to {$to}: the range must lie within scenarios 1 to {$count}."]);
        }

        try {
            $plans = $study->plan($from, $to);
        } catch (RuntimeException $e) {
            // A name pool that runs dry: the plan is refused with the reason.
            return new PreparedPlan($study, $from, $to, [], [$e->getMessage()]);
        }

        return new PreparedPlan($study, $from, $to, $plans, $this->writer->problems($study, $plans));
    }

    /** @return array<string, mixed> see PlanPreview::of() */
    public function preview(PreparedPlan $plan, User $owner, bool $withPrompts = true): array
    {
        return $this->preview->of($plan, $owner, $withPrompts);
    }

    /**
     * Writes every run of the range; writing again after an abort continues it.
     *
     * @param  (callable(int $scenario): void)|null  $progress
     *
     * @throws PlanRefused
     */
    public function apply(PreparedPlan $plan, User $owner, ?callable $progress = null): void
    {
        if (! $plan->isAcceptable()) {
            throw new PlanRefused($plan->problems);
        }

        $this->writer->write($plan->study, $plan->plans, $owner, $progress);
    }
}

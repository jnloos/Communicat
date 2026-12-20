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

    /** @param  list<string>  $batches */
    public function prepare(Study $study, array $batches): PreparedPlan
    {
        if ($batches === []) {
            return new PreparedPlan($study, $batches, [], ['No batch to plan.']);
        }

        foreach ($batches as $batch) {
            if (! in_array($batch, $study->batches(), true)) {
                return new PreparedPlan($study, $batches, [], ["Batch {$batch}: not one of the study's batches (".implode(', ', $study->batches()).').']);
            }
        }

        try {
            $plans = BatchPlans::of($study, $batches);
        } catch (RuntimeException $e) {
            // A name pool that runs dry: the plan is refused with the reason.
            return new PreparedPlan($study, $batches, [], [$e->getMessage()]);
        }

        return new PreparedPlan($study, $batches, $plans, $this->writer->problems($study, $plans));
    }

    /** @return array<string, mixed> see PlanPreview::of() */
    public function preview(PreparedPlan $plan, User $owner, bool $withPrompts = true): array
    {
        return $this->preview->of($plan, $owner, $withPrompts);
    }

    /**
     * Writes every run of the batches; writing again after an abort continues it.
     *
     * @param  (callable(string $batch): void)|null  $progress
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

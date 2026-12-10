<?php

namespace App\Services\Study\Planning;

use App\Models\User;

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

    public function prepare(string $json, int $from, int $to): PreparedPlan
    {
        try {
            $manifest = Manifest::fromJson($json);
        } catch (InvalidManifest $exception) {
            return new PreparedPlan(null, $from, $to, [], $exception->problems);
        }

        $count = count($manifest->scenarios());

        if ($from < 1 || $from > $to || $to > $count) {
            return new PreparedPlan($manifest, $from, $to, [], ["Scenarios {$from} to {$to}: the range must lie within scenarios 1 to {$count}."]);
        }

        $plans = (new Planner)->plan($manifest, $from, $to);

        return new PreparedPlan($manifest, $from, $to, $plans, $this->writer->problems($manifest, $plans));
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

        $this->writer->write($plan->manifest, $plan->plans, $owner, $progress);
    }
}

<?php

namespace App\Services\Study\Control;

use App\Models\Project;
use App\Services\Study\StudyRuns;

/**
 * Thesis study, see docs/study.md.
 *
 * Starts the scenario feed on a study: what `study:queue --by-scenario` does, shared with the
 * dashboard. Queues the open runs of the lowest scenario that has some, then writes the feed
 * state (in that order, so no study:feed tick sees the scenario without job rows). Both callers
 * start by hand, so the start is logged here.
 */
final class StartFeed
{
    public function __construct(
        private readonly OpenScenarios $scenarios,
        private readonly QueueRuns $queueRuns,
        private readonly ScenarioFeed $feed,
    ) {}

    /**
     * @param  string|null  $study  the study tag; null means the newest study
     *
     * @throws ControlRefused
     */
    public function start(?string $study = null, ?string $seed = null): FeedStart
    {
        $active = $this->feed->state();

        // One feed at a time, for every caller: replacing one silently would leave its scenario queued.
        if ($active !== null) {
            throw new ControlRefused(
                "A feed is already active (scenario {$active['scenario']}); stop it first (study:feed --stop).",
                'feed_active',
                ['scenario' => $active['scenario']],
            );
        }

        $study ??= StudyRuns::newest();
        $next = $study === null ? null : $this->scenarios->next($study);

        if ($next === null) {
            throw new ControlRefused("Study {$study} has no open runs; no feed started.", 'no_open_runs', ['study' => (string) $study]);
        }

        [$scenario, $ids] = $next;
        $report = $this->queueRuns->queue(Project::whereKey($ids)->get(), $seed);
        $this->feed->start($study, $scenario, $seed);
        ManualEvent::record('manual_feed_started', ['study' => $study]);

        return new FeedStart($study, $scenario, $report);
    }
}

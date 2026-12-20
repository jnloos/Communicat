<?php

namespace App\Services\Study\Control;

use App\Models\Project;
use App\Services\Study\StudyRuns;

/**
 * Thesis study, see docs/study.md.
 *
 * Starts the batch feed on a study: what `study:queue {study}` does, shared with the
 * dashboard. Queues the open runs of the lowest batch that has some, then writes the feed
 * state (in that order, so no study:feed tick sees the batch without job rows). Both callers
 * start by hand, so the start is logged here.
 */
final class StartFeed
{
    public function __construct(
        private readonly OpenBatches $batches,
        private readonly QueueRuns $queueRuns,
        private readonly BatchFeed $feed,
    ) {}

    /**
     * @param  string|null  $study  the study tag; null means the newest study
     * @param  list<string>|null  $batches  feed only these batches; null for every batch of the study
     *
     * @throws ControlRefused
     */
    public function start(?string $study = null, ?array $batches = null, ?string $seed = null): FeedStart
    {
        $active = $this->feed->state();

        // One feed at a time, for every caller: replacing one silently would leave its batch queued.
        if ($active !== null) {
            throw new ControlRefused(
                "A feed is already active (batch {$active['batch']}); stop it first (study:feed --stop).",
                'feed_active',
                ['batch' => $active['batch']],
            );
        }

        $study ??= StudyRuns::newest();
        $next = $study === null ? null : $this->batches->next($study, only: $batches);

        if ($next === null) {
            throw new ControlRefused("Study {$study} has no open runs; no feed started.", 'no_open_runs', ['study' => (string) $study]);
        }

        [$batch, $ids] = $next;
        $report = $this->queueRuns->queue(Project::whereKey($ids)->get(), $seed);
        $this->feed->start($study, $batch, $seed, $batches);
        ManualEvent::record('manual_feed_started', ['study' => $study]);

        return new FeedStart($study, $batch, $report);
    }
}

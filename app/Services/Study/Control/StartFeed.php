<?php

namespace App\Services\Study\Control;

use App\Models\Project;
use App\Services\Study\StudyRuns;

/**
 * Starts the batch feed (study:queue {study}, dashboard) and logs the start. Queues the first open batch before
 * writing the feed state, so no tick sees a batch without job rows.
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
    public function start(?string $study = null, ?array $batches = null, bool $shuffle = false): FeedStart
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
        $report = $this->queueRuns->queue(Project::whereKey($ids)->get(), $shuffle);
        $this->feed->start($study, $batch, $shuffle, $batches);
        ManualEvent::record('manual_feed_started', ['study' => $study]);

        return new FeedStart($study, $batch, $report);
    }
}

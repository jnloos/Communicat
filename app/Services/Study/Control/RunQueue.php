<?php

namespace App\Services\Study\Control;

use App\Jobs\RunStudyProject;
use Illuminate\Bus\UniqueLock;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Support\Facades\Bus;

/**
 * Thesis study, see docs/study.md.
 *
 * Queues one run on the study queue; the one way study:queue, study:continue and
 * study:replace start a chain.
 */
final class RunQueue
{
    /**
     * Takes the job's unique lock itself, which dispatch() would take silently, so the
     * summary can tell a queued run from one whose chain is already queued or running.
     * A lock without a job row is stale (its job failed while being reserved): released,
     * so the run is queued again. A running job keeps its row until its successor is queued.
     * shortcut: skips PendingDispatch's unique-job context, which only helps a job that cannot
     * be unserialized (this one holds an int); use dispatch() again if the job ever holds a model.
     *
     * @param  array<int, true>  $pending  runs with a job row, from QueuedRuns::ids()
     * @param  (callable(string): void)|null  $warn  told when a stale lock was released
     * @return bool false when the run's chain is already queued or running
     */
    public function queue(int $projectId, array $pending, ?callable $warn = null): bool
    {
        // A parked run waits as a delayed row, longer than a unique lock may live.
        if (isset($pending[$projectId])) {
            return false;
        }

        $job = new RunStudyProject($projectId);
        $lock = new UniqueLock(app(Cache::class));

        if (! $lock->acquire($job)) {
            $warn !== null && $warn("Run {$projectId}: released a stale unique lock (no job row).");
            $lock->release($job);

            if (! $lock->acquire($job)) {
                return false;
            }
        }

        Bus::dispatch($job);

        return true;
    }
}

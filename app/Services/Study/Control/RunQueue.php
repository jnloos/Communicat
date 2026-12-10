<?php

namespace App\Services\Study\Control;

use App\Jobs\RunStudyProject;

/**
 * Thesis study, see docs/study.md.
 *
 * Queues one run on the study queue; the one way study:queue, study:continue and
 * study:replace start a chain.
 */
final class RunQueue
{
    /**
     * A second chain from a race (two study:queue at once) ends itself: its turn loses the
     * unique job_logs(project_id, turn_index) index (TurnRunner::TURN_TAKEN), at the cost of one turn.
     *
     * @param  array<int, true>  $pending  runs with a job row, from QueuedRuns::ids()
     * @return bool false when the run's chain is already queued or running
     */
    public function queue(int $projectId, array $pending): bool
    {
        // A parked run waits as a delayed row.
        if (isset($pending[$projectId])) {
            return false;
        }

        RunStudyProject::dispatch($projectId);

        return true;
    }
}

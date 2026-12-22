<?php

namespace App\Services\Study\Control;

use App\Discussion\Metrics\SpokenTurns;
use App\Jobs\RunStudyProject;
use App\Models\Project;
use Illuminate\Support\Collection;

/**
 * Queues the unfinished runs among the given projects: what `study:queue` does, shared with the
 * dashboard and the batch feed. Finished, superseded and unbudgeted runs are skipped, and a run
 * already queued is not queued again.
 */
final class QueueRuns
{
    public function __construct(
        private readonly SpokenTurns $spokenTurns,
        private readonly GiveUp $giveUp,
        private readonly QueuedRuns $queuedRuns,
    ) {}

    /**
     * @param  Collection<int, Project>  $projects
     */
    public function queue(Collection $projects, bool $shuffle = false): QueueReport
    {
        $superseded = $projects->whereIn('id', $this->giveUp->marked($projects->pluck('id')->all()));
        $unbudgeted = $projects->whereNotIn('id', $superseded->pluck('id')->all())->whereNull('turn_budget');
        $open = $this->open($projects);

        // A parked run waits as a delayed row. A second chain from a race (two study:queue at once) is harmless:
        // the per-run lock runs one turn at a time, and every turn claims its index in the unique job_logs(project_id, turn_index).
        $pending = $this->queuedRuns->ids();
        $toQueue = array_filter(($shuffle ? $open->shuffle() : $open->sortBy('id'))->all(), fn (Project $project) => ! isset($pending[$project->id]));

        foreach ($toQueue as $project) {
            RunStudyProject::dispatch($project->id);
        }

        $queued = count($toQueue);

        return new QueueReport(
            queued: $queued,
            alreadyQueued: $open->count() - $queued,
            finished: $projects->count() - $open->count() - $unbudgeted->count() - $superseded->count(),
            superseded: $superseded->count(),
            unbudgeted: array_map('intval', $unbudgeted->pluck('id')->all()),
        );
    }

    /**
     * The one definition of an open run: budgeted, not finished, not given up.
     *
     * @param  Collection<int, Project>  $projects
     * @return Collection<int, Project>
     */
    public function open(Collection $projects): Collection
    {
        $spoken = $this->spokenTurns->counts($projects);
        $superseded = $this->giveUp->marked($projects->pluck('id')->all());

        return $projects->whereNotNull('turn_budget')->whereNotIn('id', $superseded)
            ->filter(fn (Project $project) => ($spoken[$project->id] ?? 0) < $project->turn_budget);
    }
}

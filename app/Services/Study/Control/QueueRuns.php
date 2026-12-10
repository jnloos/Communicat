<?php

namespace App\Services\Study\Control;

use App\Discussion\Metrics\SpokenTurns;
use App\Jobs\RunStudyProject;
use App\Models\Project;
use Illuminate\Support\Collection;
use Random\Engine\Xoshiro256StarStar;
use Random\Randomizer;

/**
 * Thesis study, see docs/study.md.
 *
 * Queues the unfinished runs among the given projects: what `study:queue` does, shared with the
 * dashboard and the scenario feed. Finished, superseded and unbudgeted runs are skipped, and a run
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
    public function queue(Collection $projects, ?string $seed = null): QueueReport
    {
        $superseded = $projects->whereIn('id', $this->giveUp->marked($projects->pluck('id')->all()));
        $unbudgeted = $projects->whereNotIn('id', $superseded->pluck('id')->all())->whereNull('turn_budget');
        $open = $this->open($projects);

        // A parked run waits as a delayed row. A second chain from a race (two study:queue at once) is harmless:
        // the per-run lock runs one turn at a time, and every turn claims its index in the unique job_logs(project_id, turn_index).
        $pending = $this->queuedRuns->ids();
        $toQueue = array_filter($this->ordered($open, $seed), fn (Project $project) => ! isset($pending[$project->id]));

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

    /** @param  Collection<int, Project>  $projects */
    private function ordered(Collection $projects, ?string $seed): array
    {
        $list = $projects->sortBy('id')->values()->all();

        if ($seed === null) {
            return $list;
        }

        return (new Randomizer(new Xoshiro256StarStar(hash('sha256', $seed, binary: true))))->shuffleArray($list);
    }
}

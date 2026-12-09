<?php

namespace App\Services\Study\Control;

use App\Discussion\Metrics\SpokenTurns;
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
        private readonly RunQueue $runQueue,
    ) {}

    /**
     * @param  Collection<int, Project>  $projects
     * @param  (callable(string): void)|null  $warn  told when a stale unique lock was released
     */
    public function queue(Collection $projects, ?string $seed = null, ?callable $warn = null): QueueReport
    {
        $spoken = $this->spokenTurns->counts($projects);
        $superseded = $projects->whereIn('id', $this->giveUp->markedAmong($projects->pluck('id')->all()));
        $candidates = $projects->whereNotIn('id', $superseded->pluck('id')->all());
        $unbudgeted = $candidates->whereNull('turn_budget');
        $open = $candidates->whereNotNull('turn_budget')
            ->filter(fn (Project $project) => ($spoken[$project->id] ?? 0) < $project->turn_budget);

        $pending = $this->queuedRuns->ids();
        $queued = count(array_filter($this->ordered($open, $seed), fn (Project $project) => $this->runQueue->queue($project->id, $pending, $warn)));

        return new QueueReport(
            queued: $queued,
            alreadyQueued: $open->count() - $queued,
            finished: $projects->count() - $open->count() - $unbudgeted->count() - $superseded->count(),
            superseded: $superseded->count(),
            unbudgeted: array_map('intval', $unbudgeted->pluck('id')->all()),
        );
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

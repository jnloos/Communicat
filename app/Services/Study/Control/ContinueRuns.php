<?php

namespace App\Services\Study\Control;

use App\Discussion\Metrics\SpokenTurns;
use App\Models\JobLog;
use App\Models\Project;
use App\Models\StudyEvent;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Thesis study, see docs/study.md.
 *
 * Restarts given-up runs (tag `superseded`): what `study:continue` does, shared with the dashboard.
 * The run goes on from its last spoken turn to its budget. The run_continued event carries the
 * newest job_logs id, which RunHealth counts from, so the run gets a fresh 10/20/30 budget instead
 * of being given up again at its next failed turn.
 */
final class ContinueRuns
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
    public function continue(Collection $projects, ?callable $warn = null): ContinueReport
    {
        $spoken = $this->spokenTurns->counts($projects);
        $marked = $this->giveUp->markedAmong($projects->pluck('id')->all());
        $pending = $this->queuedRuns->ids();
        $outcomes = $turns = $already = [];

        foreach ($projects as $project) {
            $done = $spoken[$project->id] ?? 0;

            if (! in_array($project->id, $marked, true)) {
                $outcomes[$project->id] = ContinueReport::NOT_GIVEN_UP;
            } elseif ($project->turn_budget === null) {
                $outcomes[$project->id] = ContinueReport::NO_BUDGET;
            } elseif ($done >= $project->turn_budget) {
                $outcomes[$project->id] = ContinueReport::FINISHED;
            } else {
                $outcomes[$project->id] = ContinueReport::CONTINUED;
                $turns[$project->id] = $done;
                $this->unmarkAndRecord($project, $done);

                if (! $this->runQueue->queue($project->id, $pending, $warn)) {
                    $already[] = $project->id;
                }
            }
        }

        return new ContinueReport($outcomes, $turns, $already);
    }

    /**
     * The given-up runs that are not finished: what a continue could bring back.
     *
     * @return Collection<int, array{id: int, spoken: int, budget: int}>
     */
    public function givenUp(): Collection
    {
        $projects = Project::whereKey($this->giveUp->all())->whereNotNull('turn_budget')->orderBy('id')->get();
        $spoken = $this->spokenTurns->counts($projects);

        return $projects
            ->filter(fn (Project $project) => ($spoken[$project->id] ?? 0) < $project->turn_budget)
            ->map(fn (Project $project) => ['id' => $project->id, 'spoken' => $spoken[$project->id] ?? 0, 'budget' => $project->turn_budget])
            ->values();
    }

    private function unmarkAndRecord(Project $project, int $turns): void
    {
        // Together: an unmarked run without its cutoff would be queued by study:queue with the old streak of 30.
        DB::transaction(function () use ($project, $turns) {
            $this->giveUp->unmark($project);
            StudyEvent::create([
                'kind' => 'run_continued',
                'level' => 'info',
                'message' => "Run {$project->id} ({$project->title}) continued by hand from its {$turns} spoken turns of {$project->turn_budget}.",
                'project_id' => $project->id,
                'job_log_id' => JobLog::max('id'),
            ]);
        });
    }
}

<?php

namespace App\Console\Commands\Study;

use App\Discussion\Metrics\SpokenTurns;
use App\Models\JobLog;
use App\Models\Project;
use App\Models\StudyEvent;
use App\Services\Study\Control\GiveUp;
use App\Services\Study\Control\PauseFlag;
use App\Services\Study\Control\QueuedRuns;
use App\Services\Study\Control\RunQueue;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Thesis study, see docs/study.md.
 *
 * Restarts runs that were given up (tag `superseded`), by hand and later, e.g. after the cause
 * is fixed. The run goes on from its last spoken turn to its budget. The run_continued event
 * carries the newest job_logs id, which RunHealth counts from, so the run gets a fresh
 * 10/20/30 budget instead of being given up again at its next failed turn.
 */
class ContinueStudyRuns extends Command
{
    use SelectsProjects;

    protected $signature = 'study:continue
        {projects?* : Project ids}
        {--group= : Every project in this sidebar group}';

    protected $description = 'Queue given-up study runs again, with a fresh failure budget.';

    public function handle(SpokenTurns $spokenTurns, GiveUp $giveUp, PauseFlag $pause, QueuedRuns $queuedRuns, RunQueue $runQueue): int
    {
        $projects = $this->projects();

        if ($projects === null) {
            return self::FAILURE;
        }

        $spoken = $spokenTurns->counts($projects);
        $marked = $giveUp->markedAmong($projects->modelKeys());
        $pending = $queuedRuns->ids();
        $counts = ['continued' => 0, 'not given up' => 0, 'finished' => 0];

        foreach ($projects as $project) {
            $turns = $spoken[$project->id] ?? 0;

            if (! in_array($project->id, $marked, true)) {
                $this->line("Skipped run {$project->id}: not given up.");
                $counts['not given up']++;
            } elseif ($project->turn_budget === null) {
                $this->warn("Skipped run {$project->id}: no turn budget, a study job would never end.");
            } elseif ($turns >= $project->turn_budget) {
                $this->line("Skipped run {$project->id}: already finished.");
                $counts['finished']++;
            } else {
                $this->continue($project, $turns, $giveUp, $runQueue, $pending);
                $counts['continued']++;
            }
        }

        if ($pause->active()) {
            $this->warn('Study is paused: the runs are queued, but no worker takes them before study:resume.');
        }

        $this->table(['', ''], [
            ['Continued', $counts['continued']],
            ['Skipped, not given up', $counts['not given up']],
            ['Skipped, finished', $counts['finished']],
        ]);

        return self::SUCCESS;
    }

    /** @param  array<int, true>  $pending */
    private function continue(Project $project, int $turns, GiveUp $giveUp, RunQueue $runQueue, array $pending): void
    {
        // Together: an unmarked run without its cutoff would be queued by study:queue with the old streak of 30.
        DB::transaction(function () use ($project, $turns, $giveUp) {
            $giveUp->unmark($project);
            StudyEvent::create([
                'kind' => 'run_continued',
                'level' => 'info',
                'message' => "Run {$project->id} ({$project->title}) continued by hand from its {$turns} spoken turns of {$project->turn_budget}.",
                'project_id' => $project->id,
                'job_log_id' => JobLog::max('id'),
            ]);
        });

        if (! $runQueue->queue($project->id, $pending, $this->warn(...))) {
            $this->warn("Run {$project->id}: unmarked, but a job of it is already queued or running; that chain goes on.");
        }
    }
}

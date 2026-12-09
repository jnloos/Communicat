<?php

namespace App\Console\Commands\Study;

use App\Services\Study\Control\ContinueReport;
use App\Services\Study\Control\ContinueRuns;
use App\Services\Study\Control\PauseFlag;
use Illuminate\Console\Command;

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

    public function handle(ContinueRuns $continue, PauseFlag $pause): int
    {
        $projects = $this->projects();

        if ($projects === null) {
            return self::FAILURE;
        }

        $report = $continue->continue($projects, $this->warn(...));

        foreach ($report->outcomes as $id => $outcome) {
            match ($outcome) {
                ContinueReport::NOT_GIVEN_UP => $this->line("Skipped run {$id}: not given up."),
                ContinueReport::NO_BUDGET => $this->warn("Skipped run {$id}: no turn budget, a study job would never end."),
                ContinueReport::FINISHED => $this->line("Skipped run {$id}: already finished."),
                default => null,
            };
        }

        foreach ($report->alreadyQueued as $id) {
            $this->warn("Run {$id}: unmarked, but a job of it is already queued or running; that chain goes on.");
        }

        if ($pause->active()) {
            $this->warn('Study is paused: the runs are queued, but no worker takes them before study:resume.');
        }

        $this->table(['', ''], [
            ['Continued', $report->count(ContinueReport::CONTINUED)],
            ['Skipped, not given up', $report->count(ContinueReport::NOT_GIVEN_UP)],
            ['Skipped, finished', $report->count(ContinueReport::FINISHED)],
        ]);

        return self::SUCCESS;
    }
}

<?php

namespace App\Console\Commands\Study;

use App\Models\Project;
use App\Services\Study\Control\ControlRefused;
use App\Services\Study\Control\ReplaceRun;
use Illuminate\Console\Command;

/** Thesis study, see docs/study.md and Control\ReplaceRun, which does the work. */
class ReplaceStudyRun extends Command
{
    protected $signature = 'study:replace
        {project : Id of a given-up run of a study wave}';

    protected $description = 'Write a given-up study run again as an identical replacement (key suffix :a2 up to :a9) and queue it.';

    public function handle(ReplaceRun $replace): int
    {
        $project = Project::find($this->argument('project'));

        if ($project === null) {
            $this->error("Unknown project {$this->argument('project')}.");

            return self::FAILURE;
        }

        try {
            $replacement = $replace->replace($project, $this->warn(...));
        } catch (ControlRefused $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info("Replacement project {$replacement->project->id}, key {$replacement->key}, queued. Run {$project->id} stays given up.");

        return self::SUCCESS;
    }
}

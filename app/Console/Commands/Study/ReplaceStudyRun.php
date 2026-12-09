<?php

namespace App\Console\Commands\Study;

use App\Models\Project;
use App\Services\Study\Control\ControlRefused;
use App\Services\Study\Control\ReplaceRun;
use Illuminate\Console\Command;

/**
 * Thesis study, see docs/study.md.
 *
 * An emergency tool: a run that cannot get through is written again from its own plan,
 * identical in personas, seats, seed, topic, model, budget and pipeline, under the key
 * `...:a2` (at most `:a3`). The old run stays given up and in the export. The paper treats
 * a replacement as a noted deviation; study:continue is the normal way back.
 *
 * The work is Control\ReplaceRun, shared with the dashboard.
 */
class ReplaceStudyRun extends Command
{
    protected $signature = 'study:replace
        {project : Id of a given-up run of a study wave}
        {--attempt= : Force the attempt number (2 or 3); without it the next free one}';

    protected $description = 'Write a given-up study run again as an identical replacement (key suffix :a2, :a3) and queue it.';

    public function handle(ReplaceRun $replace): int
    {
        $project = Project::find($this->argument('project'));

        if ($project === null) {
            $this->error("Unknown project {$this->argument('project')}.");

            return self::FAILURE;
        }

        try {
            $replacement = $replace->replace($project, $this->option('attempt') === null ? null : (int) $this->option('attempt'), $this->warn(...));
        } catch (ControlRefused $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info("Replacement project {$replacement->project->id}, key {$replacement->key}, queued. Run {$project->id} stays given up.");

        return self::SUCCESS;
    }
}

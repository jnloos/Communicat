<?php

namespace App\Console\Commands;

use App\Discussion\Metrics\SpokenTurns;
use App\Models\Project;
use Illuminate\Console\Command;

/**
 * Lists every discussion with its settings and progress. Progress counts spoken turns (SpokenTurns rule), not finished jobs.
 */
class ListProjects extends Command
{
    protected $signature = 'project:list';

    protected $description = 'List the discussions with their pipeline, model, seed and progress.';

    public function handle(SpokenTurns $spokenTurns): int
    {
        $query = Project::query()->withCount('experts')->orderBy('id');

        $projects = $query->get();

        if ($projects->isEmpty()) {
            $this->warn('No projects.');

            return self::SUCCESS;
        }

        $spoken = $spokenTurns->counts($projects);

        $this->table(
            ['Id', 'Title', 'Pipeline', 'Model', 'Seed', 'Seats', 'Spoken'],
            $projects->map(fn (Project $project) => [
                $project->id,
                str($project->title)->limit(34),
                $project->pipeline,
                $project->model,
                $project->seed,
                $project->experts_count,
                ($spoken[$project->id] ?? 0).($project->turn_budget === null ? '' : ' / '.$project->turn_budget),
            ])->all(),
        );

        return self::SUCCESS;
    }
}

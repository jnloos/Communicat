<?php

namespace Tests\Feature\Study;

use App\Models\Expert;
use App\Models\JobLog;
use App\Models\Project;
use App\Models\TagCategory;
use App\Models\TagScope;
use App\Models\TagValue;
use App\Services\Study\Studies\Main\MainRun;

/** Main-study cells (projects tagged study, focus and duo profile, with a budget of 2 turns) for tests of the progress read model. */
trait BuildsStudyCells
{
    /** @var array<string, TagCategory> */
    private array $categories = [];

    private function value(string $category, string $name): TagValue
    {
        $this->categories[$category] ??= TagCategory::create(['scope' => TagScope::Project, 'name' => $category]);

        return $this->categories[$category]->values()->firstOrCreate(['name' => $name]);
    }

    private function cell(int $spoken = 0, string $pipeline = 'ScorePipeline'): Project
    {
        $project = Project::factory()->create(['pipeline' => $pipeline, 'turn_budget' => 2]);

        foreach ([config('study.tags.study') => 'main', MainRun::FOCUS_CATEGORY => 'S+G+E+', MainRun::DUO_CATEGORY => 'S+G+E+'] as $category => $name) {
            $value = $this->value($category, $name);
            $project->setTag($this->categories[$category], $value);
        }

        for ($turn = 1; $turn <= $spoken; $turn++) {
            $this->spokenTurn($project, $turn);
        }

        return $project;
    }

    private function spokenTurn(Project $project, int $turn): void
    {
        JobLog::create([
            'job_class' => 'App\Discussion\TurnRunner', 'project_id' => $project->id, 'status' => 'success',
            'started_at' => now(), 'finished_at' => now(), 'turn_index' => $turn, 'expert_id' => Expert::factory()->create()->id, 'words' => 10,
        ]);
    }
}

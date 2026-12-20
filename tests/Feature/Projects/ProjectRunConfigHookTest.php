<?php

namespace Tests\Feature\Projects;

use App\Models\JobLog;
use App\Models\Project;
use App\Models\ProjectLocked;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The rules of a started run (run_config set) hold for every writer of the model,
 * not only the edit form: the topic is fixed, config changes are logged.
 */
class ProjectRunConfigHookTest extends TestCase
{
    use RefreshDatabase;

    private function started(array $attributes = []): Project
    {
        return Project::factory()->create($attributes + ['run_config' => ['pipeline' => 'RoundRobinPipeline']]);
    }

    public function test_a_direct_model_change_on_a_started_project_is_logged_after_the_latest_turn(): void
    {
        $project = $this->started(['model' => 'old-model']);
        JobLog::create(['job_class' => 'x', 'project_id' => $project->id, 'status' => 'success', 'started_at' => now(), 'turn_index' => 3]);

        $project->update(['model' => 'new-model']);

        $this->assertSame(
            [['after_turn' => 3, 'field' => 'model', 'from' => 'old-model', 'to' => 'new-model']],
            $project->fresh()->run_config['changes'],
        );
        $this->assertSame('new-model', $project->fresh()->model);
    }

    public function test_a_summarize_change_is_logged_as_effective_values(): void
    {
        config(['discussion.summarize_threshold' => 20, 'discussion.summarize_oldest' => 10]);
        $project = $this->started(['summarize_threshold' => null, 'summarize_oldest' => null]);

        $project->update(['summarize_threshold' => 20, 'summarize_oldest' => 10]);
        $this->assertArrayNotHasKey('changes', $project->fresh()->run_config, 'null filled with the default is no change');

        $project->update(['summarize_threshold' => 30]);
        $this->assertSame(
            [['after_turn' => 0, 'field' => 'summarize_threshold', 'from' => 20, 'to' => 30]],
            $project->fresh()->run_config['changes'],
        );
    }

    public function test_the_topic_of_a_started_project_cannot_be_changed(): void
    {
        $project = $this->started(['description' => 'Topic']);

        try {
            $project->update(['description' => 'Other', 'model' => 'new-model']);
            $this->fail('A started project must refuse a new topic.');
        } catch (ProjectLocked) {
            $this->addToAssertionCount(1);
        }

        $fresh = $project->fresh();
        $this->assertSame('Topic', $fresh->description);
        $this->assertArrayNotHasKey('changes', $fresh->run_config);
    }

    public function test_an_unstarted_project_changes_freely_and_logs_nothing(): void
    {
        $project = Project::factory()->create(['description' => 'Topic', 'model' => 'old-model']);

        $project->update(['description' => 'Other', 'model' => 'new-model']);

        $fresh = $project->fresh();
        $this->assertSame('Other', $fresh->description);
        $this->assertSame('new-model', $fresh->model);
        $this->assertNull($fresh->run_config);
    }

    public function test_title_status_and_run_config_itself_stay_writable_on_a_started_project(): void
    {
        $project = $this->started(['title' => 'Old']);

        $project->update(['title' => 'New']);
        $project->update(['run_config' => ['pipeline' => 'RoundRobinPipeline', 'topic' => 'x']]);

        $this->assertSame('New', $project->fresh()->title);
        $this->assertSame(['pipeline' => 'RoundRobinPipeline', 'topic' => 'x'], $project->fresh()->run_config);
    }

    public function test_the_runner_can_set_run_config_while_it_is_still_null(): void
    {
        $project = Project::factory()->create(['model' => 'old-model']);

        $project->update(['run_config' => ['pipeline' => 'RoundRobinPipeline'], 'model' => 'new-model']);

        $this->assertSame(['pipeline' => 'RoundRobinPipeline'], $project->fresh()->run_config);
    }
}

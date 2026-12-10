<?php

namespace Tests\Feature\Study\Smoke;

use App\Discussion\TurnRunner;
use App\Discussion\Values\JobStatus;
use App\Events\JobLogged;
use App\Events\PipelineStageChanged;
use App\Models\Expert;
use App\Models\JobLog;
use App\Models\Project;
use App\Services\Study\Smoke\FakeLlm;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class FakeLlmTest extends TestCase
{
    use RefreshDatabase;

    public static function studyPipelines(): array
    {
        return [['ScorePipeline'], ['OrchestratorPipeline'], ['BlindQualityPipeline']];
    }

    #[DataProvider('studyPipelines')]
    public function test_a_study_pipeline_runs_on_canned_answers(string $pipeline): void
    {
        Event::fake([PipelineStageChanged::class, JobLogged::class]);
        FakeLlm::arm();

        $project = Project::factory()->create(['pipeline' => $pipeline]);
        foreach (Expert::factory()->count(3)->create() as $expert) {
            $project->addContributingExpert($expert);
        }

        foreach (range(1, 5) as $turn) {
            app(TurnRunner::class)->run($project);
        }

        $this->assertSame(array_fill(0, 5, JobStatus::Success), JobLog::where('project_id', $project->id)->orderBy('id')->pluck('status')->all());
    }

    public function test_it_refuses_any_database_but_sqlite(): void
    {
        $default = config('database.default');
        config(['database.default' => 'mysql']);

        try {
            FakeLlm::arm();
            $this->fail('FakeLlm armed on MySQL.');
        } catch (RuntimeException) {
            $this->addToAssertionCount(1);
        } finally {
            config(['database.default' => $default]); // RefreshDatabase rolls back on the default connection
        }
    }
}

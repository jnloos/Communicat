<?php

namespace Tests\Feature\Discussion;

use App\Discussion\Agents\JudgeAgent;
use App\Discussion\Agents\SelectorAgent;
use App\Discussion\Agents\SpeakAgent;
use App\Discussion\Agents\SummarizeAgent;
use App\Discussion\Agents\ThinkAgent;
use App\Discussion\Pipelines\PipelineRegistry;
use App\Discussion\TurnRunner;
use App\Discussion\Values\JobStatus;
use App\Events\JobLogged;
use App\Events\PipelineStageChanged;
use App\Models\Expert;
use App\Models\JobLog;
use App\Models\Message;
use App\Models\Project;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Fakes\FakeAgents;
use Tests\TestCase;

/**
 * Every registered pipeline must survive two turns. A pipeline that prompts a new agent needs an
 * entry in fakeAnswers().
 */
class PipelineSmokeTest extends TestCase
{
    use RefreshDatabase;

    public static function pipelineNames(): array
    {
        $names = [];

        foreach (glob(dirname(__DIR__, 3).'/app/Discussion/Pipelines/*Pipeline.php') ?: [] as $file) {
            $name = basename($file, '.php');

            if ($name !== 'TurnPipeline' && $name !== 'UnknownPipeline') {
                $names[$name] = [$name];
            }
        }

        return $names;
    }

    private function fakeAnswers(): void
    {
        // One answer per agent with every field any stage reads; each stage takes its own.
        FakeAgents::always(ThinkAgent::class, [
            'thought' => 'Ich will etwas beitragen.',
            'priority' => 3,
            'draft' => 'Ein kurzer Entwurf.',
        ]);
        FakeAgents::always(SpeakAgent::class, [
            'contribution' => 'Ein kurzer Beitrag.',
            'addressee' => null,
        ]);
        FakeAgents::always(SummarizeAgent::class, ['summary' => 'Zusammenfassung.']);

        // The expert on seat 1, which every run has.
        FakeAgents::always(SelectorAgent::class, [
            'speaker' => 'S1',
            'reasoning' => 'Weil S1 noch nicht dran war.',
        ]);
        // 'speaker' serves the seeing judge, 'label' the blind one.
        FakeAgents::always(JudgeAgent::class, [
            'speaker' => 'S1',
            'label' => 'A',
            'reasoning' => 'Der Entwurf ist konkret.',
        ]);
    }

    #[DataProvider('pipelineNames')]
    public function test_pipeline_runs_two_turns(string $name): void
    {
        Event::fake([PipelineStageChanged::class, JobLogged::class]);
        $this->fakeAnswers();

        $this->assertTrue(app(PipelineRegistry::class)->has($name), "The registry does not find [{$name}].");

        $project = Project::factory()->create(['pipeline' => $name]);
        foreach (Expert::factory()->count(3)->create() as $expert) {
            $project->addContributingExpert($expert);
        }

        app(TurnRunner::class)->run($project);
        app(TurnRunner::class)->run($project);

        $this->assertSame(2, Message::where('project_id', $project->id)->whereNotNull('expert_id')->count());
        $this->assertSame(
            [JobStatus::Success, JobStatus::Success],
            JobLog::where('project_id', $project->id)->orderBy('id')->pluck('status')->all(),
        );
        $this->assertGreaterThan(0, JobLog::where('project_id', $project->id)->min('words'));
    }
}

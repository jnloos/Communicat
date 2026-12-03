<?php

namespace Tests\Feature\Discussion;

use App\Discussion\Agents\JudgeAgent;
use App\Discussion\Agents\SelectorAgent;
use App\Discussion\Agents\SpeakAgent;
use App\Discussion\Agents\SummarizeAgent;
use App\Discussion\Agents\ThinkAgent;
use App\Discussion\TurnRunner;
use App\Events\JobLogged;
use App\Events\PipelineStageChanged;
use App\Models\Expert;
use App\Models\JobLog;
use App\Models\Message;
use App\Models\Project;
use App\Models\PromptLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Fakes\FakeAgents;
use Tests\Fakes\FakeJev;
use Tests\TestCase;

/**
 * An agent is named in every prompt by its seat ("S2"), never by its database
 * id, which would tell when the persona was created. The experts are created in
 * one order and seated in another, so a seat can never equal an id by chance.
 */
class SeatTokensInPromptsTest extends TestCase
{
    use RefreshDatabase;

    public static function pipelineNames(): array
    {
        return PipelineSmokeTest::pipelineNames();
    }

    #[DataProvider('pipelineNames')]
    public function test_no_prompt_names_an_expert_by_id_only_by_seat(string $name): void
    {
        Event::fake([PipelineStageChanged::class, JobLogged::class]);
        FakeAgents::always(ThinkAgent::class, ['thought' => 'Ein Gedanke.', 'priority' => 3, 'draft' => 'Ein Entwurf.']);
        FakeAgents::always(SpeakAgent::class, ['contribution' => 'Ein Beitrag.', 'addressee' => 'S2']);
        FakeAgents::always(SummarizeAgent::class, ['summary' => 'Zusammenfassung.']);
        FakeAgents::always(SelectorAgent::class, ['speaker' => 'S3', 'reasoning' => 'Weil.']);
        FakeAgents::always(JudgeAgent::class, ['speaker' => 'S3', 'label' => 'A', 'reasoning' => 'Weil.']);
        FakeJev::randomly();

        Expert::factory()->count(10)->create(); // ids well above the seats
        [$a, $b, $c] = Expert::factory()->count(3)->create()->all();
        $project = Project::factory()->create(['pipeline' => $name, 'summarize_threshold' => 2, 'summarize_oldest' => 1]);
        foreach ([$c, $a, $b] as $expert) {
            $project->addContributingExpert($expert);
        }

        foreach (range(1, 3) as $turn) {
            app(TurnRunner::class)->run($project->fresh());
        }

        $prompts = PromptLog::pluck('prompt')->implode("\n")
            ."\n".collect(FakeJev::prompts())->map(fn ($prompt) => $prompt->state."\n".json_encode($prompt->questions))->implode("\n");

        $this->assertDoesNotMatchRegularExpression('/\bE\d+\b/', $prompts);
        $this->assertStringContainsString("{$c->name} [S1]", $prompts);
        $this->assertStringContainsString("{$a->name} [S2]", $prompts);
        $this->assertStringContainsString("{$b->name} [S3]", $prompts);

        $this->assertTrue(Message::where('project_id', $project->id)->whereNotNull('expert_id')->get()->every(
            fn (Message $message) => $message->addressee_expert_id === $a->id || $message->expert_id === $a->id,
        ), 'S2 resolves to the expert on seat 2');

        foreach (JobLog::where('project_id', $project->id)->get() as $job) {
            $this->assertSame(['S1' => $c->id, 'S2' => $a->id, 'S3' => $b->id], $job->selection['tokens'], 'the record keeps what its tokens meant');
        }
    }
}

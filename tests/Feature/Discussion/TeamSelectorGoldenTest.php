<?php

namespace Tests\Feature\Discussion;

use App\Discussion\Support\PromptRenderer;
use App\Discussion\Values\MemoryView;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\Concerns\PromptFixtures;
use Tests\TestCase;

/**
 * Pins the team selectors' prompts with a non-empty memory.
 * Regenerate a fixture only for a deliberate prompt change.
 */
class TeamSelectorGoldenTest extends TestCase
{
    use PromptFixtures, RefreshDatabase;

    private function memory(): MemoryView
    {
        return new MemoryView([
            ['position' => 'Proposal', 'name' => 'Alice Fixture', 'token' => 'S1', 'addressee' => ['name' => 'Bob Fixture', 'token' => 'S2'], 'content' => 'Phones distract.'],
            ['position' => null, 'name' => 'Bob Fixture', 'token' => 'S2', 'addressee' => null, 'content' => 'Not always.'],
        ], 'A private thought.', 'Earlier: the group weighed focus against safety.');
    }

    private function assertRendersFixture(string $fixture, string $view, array $data): void
    {
        $expected = File::get(base_path("tests/Fixtures/prompts/{$fixture}.txt"));

        $this->assertSame($expected, app(PromptRenderer::class)->render($view, $data), $fixture);
    }

    public function test_the_blind_judge_prompt_is_unchanged(): void
    {
        $data = ['project' => $this->fixtureProject(), 'memory' => $this->memory(), 'drafts' => ['B' => 'Second draft.', 'A' => 'First draft.']];

        $this->assertRendersFixture('select.blind-judge', 'prompts.select.blind-judge', $data);
    }

    public function test_the_judge_and_orchestrator_prompts_are_unchanged_with_a_memory(): void
    {
        $data = ['memory' => $this->memory(), 'drafts' => ['S1' => ['name' => 'Alice Fixture', 'draft' => 'First draft.'], 'S2' => ['name' => 'Bob Fixture', 'draft' => 'Second draft.']]]
            + $this->promptData($this->fixtureProject());

        $this->assertRendersFixture('select.judge.memory', 'prompts.select.judge', $data);
        $this->assertRendersFixture('select.orchestrator.memory', 'prompts.select.orchestrator', $data);
    }

    public function test_the_bidding_prompt_is_unchanged_with_a_memory(): void
    {
        $data = ['memory' => $this->memory()] + $this->promptData($this->fixtureProject());

        $this->assertRendersFixture('think.prioritize.memory', 'prompts.think.prioritize', $data);
    }
}

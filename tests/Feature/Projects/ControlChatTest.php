<?php

namespace Tests\Feature\Projects;

use App\Discussion\GenerationLoop;
use App\Events\GenerationStarted;
use App\Events\GenerationStopped;
use App\Jobs\MessageGenerator;
use App\Livewire\Projects\ControlChat;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Event;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

class ControlChatTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        Event::fake([GenerationStarted::class, GenerationStopped::class]);
        Bus::fake([MessageGenerator::class]);

        $this->user = User::factory()->create();
        $this->actingAs($this->user);
    }

    private function loop(): GenerationLoop
    {
        return app(GenerationLoop::class);
    }

    private function chat(Project $project): Testable
    {
        return Livewire::test(ControlChat::class, ['project' => $project]);
    }

    /**
     * Start stays disabled until the running turn ends. The bar polls, because nothing else
     * re-renders it.
     */
    public function test_a_bar_paused_mid_turn_polls_until_the_turn_ends(): void
    {
        $project = Project::factory()->create(['user_id' => $this->user->id]);
        $this->loop()->start($project->id);
        $chat = $this->chat($project);

        $this->loop()->withLock($project->id, function () use ($chat): void {
            $chat->call('stopGenerate')
                ->assertViewHas('showGenerate', true)
                ->assertViewHas('disableGenerate', true)
                ->assertSeeHtml('wire:poll.2s');
        });

        $chat->call('$refresh')
            ->assertViewHas('disableGenerate', false)
            ->assertDontSeeHtml('wire:poll.2s');
    }

    public function test_an_idle_bar_does_not_poll(): void
    {
        $project = Project::factory()->create(['user_id' => $this->user->id]);

        $this->chat($project)
            ->assertViewHas('disableGenerate', false)
            ->assertDontSeeHtml('wire:poll');
    }

    public function test_starting_a_project_with_a_topic_starts_the_loop(): void
    {
        $project = Project::factory()->create(['user_id' => $this->user->id]);

        $this->chat($project)
            ->call('startGenerate');

        $this->assertTrue($this->loop()->isGenerating($project->id));
        Bus::assertDispatched(MessageGenerator::class);
    }
}

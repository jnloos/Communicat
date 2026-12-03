<?php

namespace Tests\Unit;

use App\Models\Expert;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** An expert's token is its seat in the run ("S2"), never its database id. */
class PromptIdTokenTest extends TestCase
{
    use RefreshDatabase;

    /** @return array{Project, list<Expert>, User} */
    private function project(): array
    {
        $owner = User::factory()->create();
        $project = Project::withoutEvents(fn () => Project::create([
            'title' => 't', 'description' => 'd', 'user_id' => $owner->id,
        ]));
        // Created in one order, seated in another, so seat and id cannot coincide by accident.
        [$alice, $bob, $cleo] = Expert::factory()->count(3)->create()->all();
        foreach ([$cleo, $alice, $bob] as $expert) {
            $project->addContributingExpert($expert);
        }
        $project->addContributingUser($owner);

        return [$project, [$cleo, $alice, $bob], $owner];
    }

    public function test_an_experts_token_is_its_seat_and_a_users_keeps_its_id(): void
    {
        [$project, $seated, $owner] = $this->project();

        $this->assertSame(['S1', 'S2', 'S3'], array_map(fn (Expert $expert) => $project->promptIdOf($expert), $seated));
        $this->assertSame(['S1' => $seated[0]->id, 'S2' => $seated[1]->id, 'S3' => $seated[2]->id], $project->promptIds());
        $this->assertSame("U{$owner->id}", $owner->promptId);
    }

    public function test_an_expert_without_a_seat_here_has_no_token(): void
    {
        [$project] = $this->project();

        $this->assertNull($project->promptIdOf(Expert::factory()->create()));
    }

    public function test_contributor_by_prompt_id_resolves_a_seat_and_a_user(): void
    {
        [$project, $seated, $owner] = $this->project();

        $this->assertTrue($project->contributorByPromptId('S2')->is($seated[1]));
        $this->assertTrue($project->contributorByPromptId(' S3 ')->is($seated[2]));
        $this->assertTrue($project->contributorByPromptId("U{$owner->id}")->is($owner));
    }

    public function test_contributor_by_prompt_id_rejects_unknown_old_or_malformed_tokens(): void
    {
        [$project, $seated] = $this->project();

        $this->assertNull($project->contributorByPromptId('S9'));
        $this->assertNull($project->contributorByPromptId("E{$seated[0]->id}"), 'the old id token resolves no longer');
        $this->assertNull($project->contributorByPromptId('Alice'));
        $this->assertNull($project->contributorByPromptId(null));
        $this->assertNull($project->contributorByPromptId('X7'));
    }
}

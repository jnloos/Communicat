<?php

namespace Tests\Feature\Study\Planning;

use App\Jobs\RunStudyProject;
use App\Models\Project;
use App\Models\StudyEvent;
use App\Models\StudyRun;
use App\Models\User;
use App\Services\Study\Control\GiveUp;
use App\Services\Study\Control\ReplaceRun;
use App\Services\Study\Planning\PlanWriter;
use App\Services\Study\Studies\Main\MainRun;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Feature\Study\PlansBatches;
use Tests\Feature\Study\RegistersFixtureStudy;
use Tests\TestCase;

class ReplaceStudyRunTest extends TestCase
{
    use RefreshDatabase, RegistersFixtureStudy;

    private MainRun $plan;

    private Project $original;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        $study = PlanWriterTest::tiny();
        $this->registerStudy($study);
        $owner = User::factory()->create(['is_admin' => true]);
        $plans = PlansBatches::range($study, 1, 1);
        app(PlanWriter::class)->write($study, $plans, $owner);

        $this->plan = $plans[5];
        $this->original = $this->runOf($this->plan->uuid);
    }

    public function test_a_replacement_keeps_the_plan_and_carries_the_attempt_suffix(): void
    {
        app(GiveUp::class)->mark($this->original);
        $projects = Project::count();

        $this->artisan('study:replace', ['project' => $this->original->id])
            ->expectsOutputToContain($this->plan->key.':a2')
            ->assertSuccessful();

        $this->assertSame($projects + 1, Project::count());
        $new = $this->runOf($this->plan->withAttempt(2)->uuid);
        $this->assertNotSame($this->original->id, $new->id);

        foreach (['description', 'model', 'pipeline', 'turn_budget'] as $column) {
            $this->assertSame($this->original->{$column}, $new->{$column}, $column);
        }
        $this->assertSame($this->plan->title().' a2', $new->title);
        $this->assertSame($this->original->experts->pluck('id')->all(), $new->experts->pluck('id')->all());
        $this->assertSame([1, 2, 3], $new->experts->pluck('pivot.seat')->all());
        $this->assertSame($this->original->attributeVisibilities(), $new->attributeVisibilities());
        $this->assertSame($this->tags($this->original), $this->tags($new));
        $cellGroup = $this->original->groupIdFor($this->original->owner);
        $this->assertNotNull($cellGroup);
        $this->assertSame($cellGroup, $new->groupIdFor($this->original->owner), 'The replacement sits in its cell group.');
        $this->assertTrue(app(GiveUp::class)->isMarked($this->original), 'The old run stays given up.');

        Queue::assertPushed(RunStudyProject::class, 1);
        Queue::assertPushed(RunStudyProject::class, fn (RunStudyProject $job) => $job->projectId === $new->id);

        $event = StudyEvent::where('kind', 'run_replaced')->sole();
        $this->assertSame([$this->original->id, 'warn'], [$event->project_id, $event->level]);
        $this->assertStringContainsString("project {$new->id}", $event->message);
        $this->assertStringContainsString($this->plan->key.':a2', $event->message);
    }

    public function test_it_refuses_a_run_that_is_not_given_up(): void
    {
        $this->artisan('study:replace', ['project' => $this->original->id])->assertFailed();

        $this->assertSame(64, Project::count());
        Queue::assertNothingPushed();
    }

    public function test_the_second_replacement_is_a3_and_a_third_is_refused(): void
    {
        app(GiveUp::class)->mark($this->original);
        $this->artisan('study:replace', ['project' => $this->original->id])->assertSuccessful();
        $second = $this->runOf($this->plan->withAttempt(2)->uuid);

        // The first replacement is still running: no second one beside it.
        $this->artisan('study:replace', ['project' => $this->original->id])->assertFailed();
        $this->assertSame(65, Project::count());

        app(GiveUp::class)->mark($second);
        $this->artisan('study:replace', ['project' => $second->id])
            ->expectsOutputToContain($this->plan->key.':a3')
            ->assertSuccessful();
        $third = $this->runOf($this->plan->withAttempt(3)->uuid);
        $this->assertSame($this->original->experts->pluck('id')->all(), $third->experts->pluck('id')->all());

        $this->assertSame(66, Project::count());
        $this->assertSame(2, StudyEvent::where('kind', 'run_replaced')->count());
    }

    public function test_attempts_go_up_to_the_ceiling_and_no_further(): void
    {
        $previous = $this->original;
        foreach (range(2, ReplaceRun::MAX_ATTEMPT) as $attempt) {
            app(GiveUp::class)->mark($previous);

            $this->artisan('study:replace', ['project' => $this->original->id])->expectsOutputToContain($this->plan->key.':a'.$attempt)->assertSuccessful();

            $previous = $this->runOf($this->plan->withAttempt($attempt)->uuid);
        }

        app(GiveUp::class)->mark($previous);
        $this->artisan('study:replace', ['project' => $this->original->id])
            ->expectsOutputToContain('at most :a'.ReplaceRun::MAX_ATTEMPT)
            ->assertFailed();
        $this->assertSame(64 + 8, Project::count());
    }

    public function test_a_run_that_is_in_no_plan_fails_clearly(): void
    {
        $stray = Project::find($this->original->id);
        StudyRun::where('project_id', $stray->id)->update(['uuid' => (string) Str::uuid()]);
        app(GiveUp::class)->mark($stray);

        $this->artisan('study:replace', ['project' => $stray->id])
            ->expectsOutputToContain('not in the plan')
            ->assertFailed();

        $this->assertSame(64, Project::count());
    }

    public function test_a_project_outside_the_study_and_an_unknown_id_fail(): void
    {
        $plain = Project::factory()->create();
        app(GiveUp::class)->mark($plain);

        $this->artisan('study:replace', ['project' => $plain->id])->assertFailed();
        $this->artisan('study:replace', ['project' => 99999])->assertFailed();

        Queue::assertNothingPushed();
    }

    public function test_the_attempt_plan_differs_in_key_uuid_and_title_only(): void
    {
        $second = $this->plan->withAttempt(2);

        $this->assertSame($this->plan->key.':a2', $second->key);
        $this->assertSame($this->plan->title().' a2', $second->title());
        $this->assertNotSame($this->plan->uuid, $second->uuid);
        $this->assertSame($this->plan->withAttempt(1)->uuid, $this->plan->uuid);
        $this->assertSame(
            array_diff_key($this->plan->toArray(), ['key' => 1, 'uuid' => 1, 'title' => 1]),
            array_diff_key($second->toArray(), ['key' => 1, 'uuid' => 1, 'title' => 1]),
        );
    }

    private function runOf(string $uuid): Project
    {
        return Project::findOrFail(StudyRun::where('uuid', $uuid)->value('project_id'));
    }

    /** @return array<string, string> category name => value name */
    private function tags(Project $project): array
    {
        return $project->tagValues()->with('category')->get()->mapWithKeys(fn ($value) => [$value->category->name => $value->name])->except([config('study.tags.superseded')])->sortKeys()->all();
    }
}

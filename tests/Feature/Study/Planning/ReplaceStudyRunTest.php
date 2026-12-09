<?php

namespace Tests\Feature\Study\Planning;

use App\Jobs\RunStudyProject;
use App\Models\Project;
use App\Models\StudyEvent;
use App\Models\StudyWave;
use App\Models\User;
use App\Services\Study\Control\GiveUp;
use App\Services\Study\Control\ReplaceRun;
use App\Services\Study\Planning\PlanCheck;
use App\Services\Study\Planning\Planner;
use App\Services\Study\Planning\RunPlan;
use App\Services\Study\Planning\WaveWriter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use ReflectionMethod;
use Tests\TestCase;

class ReplaceStudyRunTest extends TestCase
{
    use RefreshDatabase;

    private RunPlan $plan;

    private Project $original;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        $manifest = WaveWriterTest::tiny();
        $owner = User::factory()->create(['is_admin' => true]);
        app(WaveWriter::class)->write(StudyWave::record($manifest, 1, 1, 1, $owner->id), $owner);

        $this->plan = (new Planner)->plan($manifest, 1, 1)[5];
        $this->original = Project::where('uuid', $this->plan->uuid)->firstOrFail();
    }

    public function test_a_replacement_keeps_the_plan_and_carries_the_attempt_suffix(): void
    {
        app(GiveUp::class)->mark($this->original);
        $projects = Project::count();

        $this->artisan('study:replace', ['project' => $this->original->id])
            ->expectsOutputToContain($this->plan->key.':a2')
            ->assertSuccessful();

        $this->assertSame($projects + 1, Project::count());
        $new = Project::where('uuid', $this->plan->attempt(2)->uuid)->firstOrFail();
        $this->assertNotSame($this->original->uuid, $new->uuid);

        foreach (['description', 'model', 'pipeline', 'turn_budget', 'seed'] as $column) {
            $this->assertSame($this->original->{$column}, $new->{$column}, $column);
        }
        $this->assertSame($this->plan->title().' a2', $new->title);
        $this->assertSame($this->original->experts->pluck('id')->all(), $new->experts->pluck('id')->all());
        $this->assertSame([1, 2, 3], $new->experts->pluck('pivot.seat')->all());
        $this->assertSame($this->tags($this->original), $this->tags($new));
        $this->assertTrue(StudyWave::sole()->group->projects()->whereKey($new->id)->exists());
        $this->assertTrue(app(GiveUp::class)->isMarked($this->original), 'The old run stays given up.');

        Queue::assertPushed(RunStudyProject::class, 1);
        Queue::assertPushed(RunStudyProject::class, fn (RunStudyProject $job) => $job->projectId === $new->id);

        $event = StudyEvent::where('kind', 'run_replaced')->sole();
        $this->assertSame([$this->original->id, 'warn'], [$event->project_id, $event->level]);
        $this->assertStringContainsString("project {$new->id}", $event->message);
        $this->assertStringContainsString($this->plan->key.':a2', $event->message);
    }

    public function test_a_replacement_is_not_reported_as_a_stray_but_a_real_stray_is(): void
    {
        app(GiveUp::class)->mark($this->original);
        $this->artisan('study:replace', ['project' => $this->original->id])->assertSuccessful();
        $study = StudyWave::sole()->study;

        $this->assertNotContains('study project', array_column(app(PlanCheck::class)->run($study)['deviations'], 1));

        $new = Project::where('uuid', $this->plan->attempt(2)->uuid)->firstOrFail();
        $new->forceFill(['uuid' => (string) Str::uuid()])->save();

        $this->assertContains('study project', array_column(app(PlanCheck::class)->run($study)['deviations'], 1));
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
        $second = Project::where('uuid', $this->plan->attempt(2)->uuid)->firstOrFail();

        // The first replacement is still running: no second one beside it.
        $this->artisan('study:replace', ['project' => $this->original->id])->assertFailed();
        $this->assertSame(65, Project::count());

        app(GiveUp::class)->mark($second);
        $this->artisan('study:replace', ['project' => $second->id])
            ->expectsOutputToContain($this->plan->key.':a3')
            ->assertSuccessful();
        $third = Project::where('uuid', $this->plan->attempt(3)->uuid)->firstOrFail();
        $this->assertSame($this->original->experts->pluck('id')->all(), $third->experts->pluck('id')->all());

        app(GiveUp::class)->mark($third);
        $this->artisan('study:replace', ['project' => $this->original->id])
            ->expectsOutputToContain('at most :a3')
            ->assertFailed();

        $this->assertSame(66, Project::count());
        $this->assertSame(2, StudyEvent::where('kind', 'run_replaced')->count());
    }

    public function test_the_attempt_option_forces_a_free_attempt_within_the_limit(): void
    {
        app(GiveUp::class)->mark($this->original);

        $this->artisan('study:replace', ['project' => $this->original->id, '--attempt' => 4])->assertFailed();
        $this->artisan('study:replace', ['project' => $this->original->id, '--attempt' => 3])->assertSuccessful();

        $this->assertTrue(Project::where('uuid', $this->plan->attempt(3)->uuid)->exists());
        $this->assertFalse(Project::where('uuid', $this->plan->attempt(2)->uuid)->exists());
    }

    public function test_force_allows_attempts_up_to_the_hard_ceiling_and_no_further(): void
    {
        $previous = $this->original;
        foreach (range(2, ReplaceRun::HARD_MAX_ATTEMPT) as $attempt) {
            app(GiveUp::class)->mark($previous);
            $arguments = ['project' => $this->original->id] + ($attempt > ReplaceRun::MAX_ATTEMPT ? ['--force' => true] : []);

            $this->artisan('study:replace', $arguments)->expectsOutputToContain($this->plan->key.':a'.$attempt)->assertSuccessful();

            $previous = Project::where('uuid', $this->plan->attempt($attempt)->uuid)->firstOrFail();
        }

        app(GiveUp::class)->mark($previous);
        $this->artisan('study:replace', ['project' => $this->original->id, '--force' => true])
            ->expectsOutputToContain('at most :a'.ReplaceRun::HARD_MAX_ATTEMPT)
            ->assertFailed();
        $this->assertSame(64 + 8, Project::count());
    }

    public function test_without_force_a4_is_refused_and_the_message_points_to_force(): void
    {
        $previous = $this->original;
        foreach ([2, 3] as $attempt) {
            app(GiveUp::class)->mark($previous);
            $this->artisan('study:replace', ['project' => $this->original->id])->assertSuccessful();
            $previous = Project::where('uuid', $this->plan->attempt($attempt)->uuid)->firstOrFail();
        }
        app(GiveUp::class)->mark($previous);

        $this->artisan('study:replace', ['project' => $this->original->id])->expectsOutputToContain('--force')->assertFailed();
        $this->artisan('study:replace', ['project' => $this->original->id, '--attempt' => 5])->assertFailed();
        $this->assertFalse(Project::where('uuid', $this->plan->attempt(4)->uuid)->exists());
    }

    public function test_force_with_an_attempt_above_the_ceiling_is_refused(): void
    {
        app(GiveUp::class)->mark($this->original);

        $this->artisan('study:replace', ['project' => $this->original->id, '--attempt' => 10, '--force' => true])->assertFailed();
        $this->artisan('study:replace', ['project' => $this->original->id, '--attempt' => 7, '--force' => true])->assertSuccessful();

        $this->assertTrue(Project::where('uuid', $this->plan->attempt(7)->uuid)->exists());
    }

    public function test_a_forced_replacement_is_a_known_run_not_a_stray_and_can_itself_be_replaced(): void
    {
        $previous = $this->original;
        foreach (range(2, 4) as $attempt) {
            app(GiveUp::class)->mark($previous);
            $this->artisan('study:replace', ['project' => $previous->id, '--force' => true])->assertSuccessful();
            $previous = Project::where('uuid', $this->plan->attempt($attempt)->uuid)->firstOrFail();
        }

        $this->assertNotContains('study project', array_column(app(PlanCheck::class)->run(StudyWave::sole()->study)['deviations'], 1));
    }

    public function test_a_project_beyond_the_ceiling_is_still_a_stray(): void
    {
        app(GiveUp::class)->mark($this->original);
        $this->artisan('study:replace', ['project' => $this->original->id, '--attempt' => 9, '--force' => true])->assertSuccessful();
        Project::where('uuid', $this->plan->attempt(9)->uuid)->firstOrFail()->forceFill(['uuid' => RunPlan::uuidOf($this->plan->key.':a10')])->save();

        $this->assertContains('study project', array_column(app(PlanCheck::class)->run(StudyWave::sole()->study)['deviations'], 1));
    }

    public function test_the_dashboard_replace_stays_within_the_default_limit(): void
    {
        $signature = (new ReflectionMethod(ReplaceRun::class, 'replace'))->getParameters();

        $this->assertSame('force', $signature[3]->getName());
        $this->assertFalse($signature[3]->getDefaultValue());
        $this->assertStringNotContainsString('force', file_get_contents(app_path('Livewire/Study/ProgressPage.php')));
    }

    public function test_a_run_that_is_in_no_plan_fails_clearly(): void
    {
        $stray = Project::find($this->original->id);
        $stray->forceFill(['uuid' => (string) Str::uuid()])->save();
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

    public function test_the_attempt_plan_differs_in_key_and_uuid_only(): void
    {
        $second = $this->plan->attempt(2);

        $this->assertSame($this->plan->key.':a2', $second->key);
        $this->assertNotSame($this->plan->uuid, $second->uuid);
        $this->assertSame($this->plan->attempt(1)->uuid, $this->plan->uuid);
        $this->assertSame(
            array_diff_key($this->plan->toArray(), ['key' => 1, 'uuid' => 1, 'title' => 1]),
            array_diff_key($second->toArray(), ['key' => 1, 'uuid' => 1, 'title' => 1]),
        );
    }

    /** @return array<string, string> category name => value name */
    private function tags(Project $project): array
    {
        return $project->tagValues()->with('category')->get()->mapWithKeys(fn ($value) => [$value->category->name => $value->name])->except([config('study.tags.superseded')])->sortKeys()->all();
    }
}

<?php

namespace Tests\Feature\Study\Planning;

use App\Models\Expert;
use App\Models\PersonaAttribute;
use App\Models\Project;
use App\Models\TagCategory;
use App\Models\User;
use App\Services\Study\Planning\StudyPlanning;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Study\FixtureStudy;
use Tests\Feature\Study\RegistersFixtureStudy;
use Tests\TestCase;

class PlanStudyCommandTest extends TestCase
{
    use RefreshDatabase, RegistersFixtureStudy;

    protected function setUp(): void
    {
        parent::setUp();

        User::factory()->create(['is_admin' => true]);
    }

    public function test_a_dry_run_writes_nothing_and_shows_every_section_and_one_prompt_per_batch(): void
    {
        $this->registerStudy(FixtureStudy::fixture('probe-manifest.json'));
        $before = $this->counts();

        $command = $this->artisan('study:plan', ['study' => 'probe', '--batches' => 'S01-S06', '--dry-run' => true])
            ->expectsOutputToContain('Runs')
            ->expectsOutputToContain('Personas')
            ->expectsOutputToContain('Focus seat')
            ->expectsOutputToContain('Focus subgroup')
            ->expectsOutputToContain('First names')
            ->expectsOutputToContain('Full names in two instances');

        foreach (range(1, 6) as $scenario) {
            $command->expectsOutputToContain(sprintf('Prompt, batch S%02d', $scenario));
        }
        // One write holds a whole prompt, and an expectation matches one write: check the topic only.
        $command->expectsOutputToContain('Should the bakery switch to a four-day week?')
            ->assertSuccessful();
        $command->run();

        $this->assertSame($before, $this->counts());
    }

    public function test_a_registered_study_plans_by_its_name(): void
    {
        $this->artisan('study:plan', ['study' => 'main', '--batches' => 'S01', '--dry-run' => true])
            ->expectsOutputToContain('Focus seat')
            ->assertSuccessful();

        $this->assertSame(0, Project::count());
    }

    public function test_an_unknown_study_fails_and_lists_the_registered_ones(): void
    {
        $this->artisan('study:plan', ['study' => 'nope', '--batches' => 'S01', '--dry-run' => true])
            ->expectsOutputToContain('registered: main, mini')
            ->assertFailed();
    }

    public function test_a_pool_that_runs_dry_refuses_the_plan(): void
    {
        $data = FixtureStudy::decode('probe-manifest.json');
        // Leave (G+, BO) three pairs where a scenario needs four.
        $data['first_names']['BO']['G+'] = array_slice($data['first_names']['BO']['G+'], 0, 1);
        $data['last_names']['BO'] = array_slice($data['last_names']['BO'], 0, 3);
        $this->registerStudy(new FixtureStudy($data));

        $this->artisan('study:plan', ['study' => 'probe', '--batches' => 'S01-S06', '--dry-run' => true])
            ->expectsOutputToContain('no name left in pot G+E+, subgroup BO')
            ->assertFailed();
        $this->assertSame(0, Project::count());
    }

    public function test_it_needs_exactly_one_of_dry_run_and_apply(): void
    {
        $arguments = ['study' => 'tiny', '--batches' => 'S01'];

        $this->artisan('study:plan', $arguments)->expectsOutputToContain('--dry-run or --apply')->assertFailed();
        $this->artisan('study:plan', $arguments + ['--dry-run' => true, '--apply' => true])->expectsOutputToContain('--dry-run or --apply')->assertFailed();
    }

    public function test_an_unknown_batch_lists_its_reasons_and_fails(): void
    {
        $this->registerStudy(FixtureStudy::fixture('tiny-manifest.json'));
        $this->artisan('study:plan', ['study' => 'tiny', '--batches' => 'S02', '--dry-run' => true])
            ->expectsOutputToContain('Batch S02 is not one of the batches of study tiny (S01)')
            ->assertFailed();
    }

    public function test_a_plan_of_an_unknown_batch_is_refused_with_the_reason(): void
    {
        $plan = app(StudyPlanning::class)->prepare(FixtureStudy::fixture('tiny-manifest.json'), ['S02']);

        $this->assertSame([], $plan->plans);
        $this->assertSame(["Batch S02: not one of the study's batches (S01)."], $plan->problems);
        $this->assertSame(['No batch to plan.'], app(StudyPlanning::class)->prepare(FixtureStudy::fixture('tiny-manifest.json'), [])->problems);
    }

    public function test_apply_writes_the_runs_and_can_be_repeated(): void
    {
        $this->registerStudy(FixtureStudy::fixture('tiny-manifest.json'));
        $arguments = ['study' => 'tiny', '--batches' => 'S01', '--apply' => true];

        $this->artisan('study:plan', $arguments)->expectsOutputToContain('Batch S01 written')->assertSuccessful();
        $this->assertSame(64, Project::count());

        $cast = Expert::orderBy('id')->pluck('name');
        $this->artisan('study:plan', $arguments)->assertSuccessful();
        $this->assertSame(64, Project::count());
        $this->assertEquals($cast, Expert::orderBy('id')->pluck('name'));
    }

    public static function path(string $fixture): string
    {
        return __DIR__.'/../fixtures/'.$fixture;
    }

    private function counts(): array
    {
        return [Project::count(), Expert::count(), TagCategory::count(), PersonaAttribute::count()];
    }
}

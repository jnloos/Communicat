<?php

namespace Tests\Feature\Study\Planning;

use App\Models\Expert;
use App\Models\PersonaAttribute;
use App\Models\Project;
use App\Models\TagCategory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PlanStudyCommandTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        User::factory()->create(['is_admin' => true]);
    }

    public function test_a_dry_run_writes_nothing_and_shows_every_section_and_one_prompt_per_scenario(): void
    {
        $before = $this->counts();

        $command = $this->artisan('study:plan', ['manifest' => self::path('probe-manifest.json'), '--scenarios' => '1-6', '--dry-run' => true])
            ->expectsOutputToContain('Runs')
            ->expectsOutputToContain('Personas')
            ->expectsOutputToContain('Focus seat')
            ->expectsOutputToContain('Focus subgroup')
            ->expectsOutputToContain('First names')
            ->expectsOutputToContain('Full names in two instances: 0');

        foreach (range(1, 6) as $scenario) {
            $command->expectsOutputToContain("Prompt, scenario {$scenario}");
        }
        // One write holds a whole prompt, and an expectation matches one write: check the topic only.
        $command->expectsOutputToContain('Should the bakery switch to a four-day week?')
            ->assertSuccessful();
        $command->run();

        $this->assertSame($before, $this->counts());
    }

    public function test_a_study_folder_by_name_plans_like_its_manifest(): void
    {
        $this->artisan('study:plan', ['manifest' => 'main', '--scenarios' => '1-1', '--dry-run' => true])
            ->expectsOutputToContain('Focus seat')
            ->assertSuccessful();

        $this->assertSame(0, Project::count());
    }

    public function test_it_needs_exactly_one_of_dry_run_and_apply(): void
    {
        $arguments = ['manifest' => self::path('tiny-manifest.json'), '--scenarios' => '1-1'];

        $this->artisan('study:plan', $arguments)->expectsOutputToContain('--dry-run or --apply')->assertFailed();
        $this->artisan('study:plan', $arguments + ['--dry-run' => true, '--apply' => true])->expectsOutputToContain('--dry-run or --apply')->assertFailed();
    }

    public function test_a_refused_range_lists_its_reasons_and_fails(): void
    {
        $this->artisan('study:plan', ['manifest' => self::path('tiny-manifest.json'), '--scenarios' => '2-2', '--dry-run' => true])
            ->expectsOutputToContain('scenarios 1 to 1')
            ->assertFailed();
    }

    public function test_apply_writes_the_runs_and_can_be_repeated(): void
    {
        $arguments = ['manifest' => self::path('tiny-manifest.json'), '--scenarios' => '1-1', '--apply' => true];

        $this->artisan('study:plan', $arguments)->expectsOutputToContain('Scenario 1 written')->assertSuccessful();
        $this->assertSame(64, Project::count());

        $this->artisan('study:plan', $arguments)->assertSuccessful();
        $this->assertSame(64, Project::count());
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

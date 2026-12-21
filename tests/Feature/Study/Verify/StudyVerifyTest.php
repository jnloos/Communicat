<?php

namespace Tests\Feature\Study\Verify;

use App\Models\Expert;
use App\Models\JobLog;
use App\Models\Project;
use App\Models\User;
use App\Services\Study\Planning\StudyPlanning;
use App\Services\Study\Verify\IntegrityCheck;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Study\FixtureStudy;
use Tests\TestCase;

class StudyVerifyTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<Project> the runs of the one planned batch, by id */
    private array $runs;

    protected function setUp(): void
    {
        parent::setUp();

        $planning = app(StudyPlanning::class);
        $planning->apply($planning->prepare(FixtureStudy::fixture('tiny-manifest.json'), ['S01']), User::factory()->create(['is_admin' => true]));
        $this->runs = Project::orderBy('id')->get()->all();
    }

    public function test_a_clean_study_passes(): void
    {
        $this->artisan('study:verify')->expectsOutput('No violations.')->assertSuccessful();
    }

    public function test_without_any_study_run_there_is_nothing_to_violate(): void
    {
        DB::table('taggables')->delete();

        $this->artisan('study:verify')->assertSuccessful();
    }

    public function test_more_spoken_turns_than_the_budget_is_a_violation_and_exactly_the_budget_is_not(): void
    {
        $this->runs[0]->update(['turn_budget' => 2]);
        $this->runs[1]->update(['turn_budget' => 2]);
        foreach ([1, 2, 3] as $turn) {
            $this->speak($this->runs[0], $turn);
        }
        foreach ([1, 2] as $turn) {
            $this->speak($this->runs[1], $turn);
        }

        $this->assertSame([$this->runs[0]->id], $this->finding('overrun')['runs']);
    }

    public function test_a_spoken_turn_by_a_stranger_is_a_violation(): void
    {
        $this->speak($this->runs[0], 1, Expert::factory()->create()->id);
        $this->speak($this->runs[1], 1);

        $this->assertSame([$this->runs[0]->id], $this->finding('foreign_speaker')['runs']);
    }

    private function speak(Project $run, int $turn, ?int $expert = null): JobLog
    {
        return JobLog::create([
            'job_class' => 'x', 'project_id' => $run->id, 'status' => 'success', 'started_at' => now(), 'finished_at' => now(),
            'turn_index' => $turn, 'expert_id' => $expert ?? $run->contributingExperts()->first()->id, 'words' => 10,
        ]);
    }

    /** @return list<array{rule: string, message: string, runs: list<int>}> */
    private function violations(): array
    {
        return app(IntegrityCheck::class)->run();
    }

    /** @return array{rule: string, message: string, runs: list<int>} */
    private function finding(string $rule): array
    {
        $found = collect($this->violations())->firstWhere('rule', $rule);
        $this->assertNotNull($found, "No finding for {$rule}.");

        return $found;
    }
}

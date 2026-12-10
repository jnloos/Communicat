<?php

namespace Tests\Feature\Study\Verify;

use App\Models\Expert;
use App\Models\JobLog;
use App\Models\Project;
use App\Models\StudyWave;
use App\Models\User;
use App\Services\Study\Planning\WavePlanning;
use App\Services\Study\Verify\IntegrityCheck;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Study\Planning\ManifestTest;
use Tests\TestCase;

class StudyVerifyTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<Project> the runs of the one planned wave, by id */
    private array $runs;

    protected function setUp(): void
    {
        parent::setUp();

        $planning = app(WavePlanning::class);
        $planning->apply($planning->record($planning->prepare(ManifestTest::fixture('tiny-manifest.json'), 1, 1, 1), User::factory()->create(['is_admin' => true])));
        $this->runs = Project::orderBy('id')->get()->all();
    }

    public function test_a_clean_study_passes(): void
    {
        $this->artisan('study:verify')->expectsOutput('No violations.')->assertSuccessful();
    }

    public function test_without_any_wave_there_is_nothing_to_violate(): void
    {
        DB::table('study_waves')->delete();

        $this->artisan('study:verify')->assertSuccessful();
    }

    public function test_a_wave_must_share_one_commit_prompt_hash_and_model(): void
    {
        foreach ($this->runs as $index => $run) {
            $this->start($run, commit: $index === 0 ? 'bbb' : 'aaa', prompt: $index === 1 ? 'p2' : 'p1', model: $index === 2 ? 'other' : 'm1');
        }

        $violations = collect($this->violations())->where('rule', 'provenance');
        $this->assertCount(3, $violations);
        $this->assertSame([$this->runs[0]->id], $violations->first(fn ($v) => str_contains($v['message'], 'commit'))['runs']);
        $this->assertSame([$this->runs[1]->id], $violations->first(fn ($v) => str_contains($v['message'], 'prompt hash'))['runs']);
        $this->assertSame([$this->runs[2]->id], $violations->first(fn ($v) => str_contains($v['message'], 'model'))['runs']);
        $this->artisan('study:verify')->expectsOutputToContain('provenance: Wave 1')->assertFailed();
    }

    public function test_a_dirty_start_is_a_violation(): void
    {
        foreach ($this->runs as $index => $run) {
            $this->start($run, dirty: $index === 1);
        }

        $this->assertSame([$this->runs[1]->id], $this->finding('provenance')['runs']);
    }

    public function test_uniform_started_runs_pass(): void
    {
        foreach ($this->runs as $run) {
            $this->start($run);
        }

        $this->assertSame([], $this->violations());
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

    public function test_a_speaker_who_sat_in_the_recorded_cast_but_left_is_no_stranger(): void
    {
        $left = Expert::factory()->create();
        $this->runs[0]->update(['run_config' => ['cast' => [['expert_id' => $left->id]]]]);
        $this->speak($this->runs[0], 1, $left->id);

        $this->assertSame([], $this->violations());

        $this->speak($this->runs[0], 2, Expert::factory()->create()->id);
        $this->assertSame([$this->runs[0]->id], $this->finding('foreign_speaker')['runs']);
    }

    public function test_a_wave_not_applied_yet_is_not_judged(): void
    {
        StudyWave::query()->update(['applied_at' => null]);
        $this->speak($this->runs[0], 1, Expert::factory()->create()->id);

        $this->assertSame([], $this->violations());
    }

    private function start(Project $run, string $commit = 'aaa', string $prompt = 'p1', string $model = 'm1', bool $dirty = false): void
    {
        $run->update(['run_config' => ['provenance' => ['commit' => $commit, 'dirty' => $dirty, 'prompt_views' => $prompt], 'model' => ['key' => $model, 'model' => $model]]]);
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

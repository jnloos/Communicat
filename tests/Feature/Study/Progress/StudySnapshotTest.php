<?php

namespace Tests\Feature\Study\Progress;

use App\Models\StudyEvent;
use App\Services\Study\Control\PauseFlag;
use App\Services\Study\Control\PauseSource;
use App\Services\Study\Progress\StatusText;
use App\Services\Study\Progress\StudySnapshot;
use App\Models\JobLog;
use App\Models\Project;
use App\Models\PromptLog;
use App\Services\Study\Control\GiveUp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Study\BuildsStudyCells;
use Tests\Feature\Study\UsesTemporaryPauseFile;
use Tests\TestCase;

class StudySnapshotTest extends TestCase
{
    use BuildsStudyCells;
    use RefreshDatabase;
    use UsesTemporaryPauseFile;

    public function test_without_cells_it_has_none_and_is_neither_finished_nor_stalled(): void
    {
        $snapshot = StudySnapshot::read();

        $this->assertFalse($snapshot->hasCells());
        $this->assertFalse($snapshot->finished());
        $this->assertFalse($snapshot->standstill());
        $this->assertSame(0, $snapshot->remaining());
        $this->assertNull($snapshot->pause);
    }

    public function test_it_reads_remaining_turns_and_takes_the_standstill_from_the_progress_rule(): void
    {
        $this->cell(spoken: 1);
        $this->cell(spoken: 0);

        $snapshot = StudySnapshot::read();

        $this->assertTrue($snapshot->hasCells());
        $this->assertSame(3, $snapshot->remaining());
        $this->assertSame($snapshot->progress['stale'], $snapshot->standstill());
        $this->assertFalse($snapshot->finished());
    }

    public function test_a_wave_is_finished_when_every_run_is_done(): void
    {
        $this->cell(spoken: 2);

        $this->assertTrue(StudySnapshot::read()->finished());
    }

    public function test_it_carries_pause_worker_signal_and_the_ten_latest_events(): void
    {
        $this->travelTo('2026-11-16 10:00:00');
        app(PauseFlag::class)->pause('lunch', 'manual', PauseSource::Manual);
        Cache::put('study.worker.seen', now()->subSeconds(30)->timestamp);
        foreach (range(1, 12) as $i) {
            StudyEvent::create(['kind' => 'manual', 'level' => 'info', 'message' => "event {$i}"]);
        }

        $snapshot = StudySnapshot::read();

        $this->assertSame('lunch', $snapshot->pause->reason);
        $this->assertSame(now()->subSeconds(30)->timestamp, $snapshot->workerSeenAt->timestamp);
        $this->assertCount(10, $snapshot->recentEvents);
        $this->assertSame('event 12', $snapshot->recentEvents->first()->message);
    }

    public function test_the_worker_is_silent_only_with_open_runs_and_an_old_or_missing_signal(): void
    {
        $this->travelTo('2026-11-16 10:00:00');
        $this->cell(spoken: 0);

        $this->assertTrue(StudySnapshot::read()->workerSilent());

        Cache::put('study.worker.seen', now()->subMinutes(2)->timestamp);
        $this->assertFalse(StudySnapshot::read()->workerSilent());

        Cache::put('study.worker.seen', now()->subMinutes(21)->timestamp);
        $this->assertTrue(StudySnapshot::read()->workerSilent());
    }

    public function test_the_status_text_fits_discord_and_names_pause_numbers_and_pipelines(): void
    {
        $this->travelTo('2026-11-16 14:30:00');
        $this->cell(spoken: 1);
        $this->cell(spoken: 2, pipeline: 'OrchestratorPipeline');
        app(PauseFlag::class)->pause('HTTP 401', 'auth', PauseSource::Breaker);

        $text = app(StatusText::class)->summary(StudySnapshot::read());

        $this->assertLessThanOrEqual(1800, mb_strlen($text));
        $this->assertStringContainsString('PAUSED', $text);
        $this->assertStringContainsString('1/2', $text);
        $this->assertStringContainsString('ScorePipeline: 0/1', $text);
        $this->assertStringContainsString('OrchestratorPipeline: 1/1', $text);
    }

    public function test_the_status_text_without_cells_says_so(): void
    {
        $this->assertStringContainsString('focus profile', app(StatusText::class)->summary(StudySnapshot::read()));
    }

    public function test_the_current_runs_are_the_started_ones_latest_active_first_at_most_ten(): void
    {
        $started = collect(range(1, 12))->map(fn () => $this->cell(spoken: 1));
        $this->cell(spoken: 0);
        $this->cell(spoken: 2);
        app(GiveUp::class)->mark($this->cell(spoken: 1));
        // The oldest run speaks again: it is now the most recently active (budget 3, so it is still running).
        $started->first()->update(['turn_budget' => 3]);
        $this->spokenTurn($started->first(), 2);

        $current = StudySnapshot::read()->progress['current'];

        $this->assertCount(10, $current);
        $this->assertSame($started->first()->id, $current[0]['id']);
        $this->assertSame($started[11]->id, $current[1]['id']);
        $this->assertSame(['id' => $started->first()->id, 'pipeline' => 'ScorePipeline', 'spoken' => 2, 'budget' => 3], $current[0]);
        $this->assertSame(1, $current[1]['spoken']);
        $this->assertSame($started->only(range(3, 11))->pluck('id')->reverse()->values()->all(), array_column(array_slice($current, 1), 'id'), 'the two least recently active runs fall off');
    }

    public function test_tokens_are_summed_over_the_runs_and_cost_uses_the_price_per_million(): void
    {
        config(['study.cost' => ['model-a' => ['input' => 2.0, 'output' => 10.0], 'model-b' => ['input' => 1.0, 'output' => 4.0]]]);
        $run = $this->cell(spoken: 1);
        $other = $this->cell(spoken: 1);
        $outside = JobLog::create(['job_class' => 'x', 'project_id' => Project::factory()->create()->id, 'status' => 'success', 'started_at' => now(), 'turn_index' => 1]);
        $this->promptLog($run, 'model-a', 1_000_000, 500_000);
        $this->promptLog($run, 'model-a', 1_000_000, 0);
        $this->promptLog($other, 'model-b', 2_000_000, 1_000_000);
        PromptLog::create(['job_log_id' => $outside->id, 'model' => 'model-a', 'prompt' => 'p', 'response' => 'r', 'tokens_in' => 9, 'tokens_out' => 9]);

        $tokens = StudySnapshot::read()->progress['tokens'];

        $this->assertSame(4_000_000, $tokens['in']);
        $this->assertSame(1_500_000, $tokens['out']);
        // a: 2 M in * 2 + 0.5 M out * 10 = 9; b: 2 M * 1 + 1 M * 4 = 6.
        $this->assertEqualsWithDelta(15.0, $tokens['cost'], 0.0001);
        $this->assertFalse($tokens['costPartial']);
    }

    public function test_cost_is_null_without_a_price_and_partial_when_a_model_has_none(): void
    {
        $run = $this->cell(spoken: 1);
        $this->promptLog($run, 'model-a', 1_000_000, 1_000_000);
        $this->promptLog($run, 'model-b', 1_000_000, 1_000_000);

        $this->assertNull(config('study.cost'));
        $tokens = StudySnapshot::read()->progress['tokens'];
        $this->assertSame(2_000_000, $tokens['in']);
        $this->assertNull($tokens['cost']);

        config(['study.cost' => ['model-a' => ['input' => 1.0, 'output' => 1.0]]]);
        $tokens = StudySnapshot::read()->progress['tokens'];
        $this->assertEqualsWithDelta(2.0, $tokens['cost'], 0.0001);
        $this->assertTrue($tokens['costPartial']);
    }

    public function test_the_status_text_names_the_current_runs_tokens_and_cost_only_with_a_price(): void
    {
        $run = $this->cell(spoken: 1);
        $this->promptLog($run, 'model-a', 1_000_000, 500_000);

        $text = app(StatusText::class)->summary(StudySnapshot::read());

        $this->assertStringContainsString("#{$run->id} 1/2", $text);
        $this->assertStringContainsString('1.0 M', $text);
        $this->assertStringNotContainsString('$', $text);

        config(['study.cost' => ['model-a' => ['input' => 2.0, 'output' => 10.0]]]);
        $this->assertStringContainsString('$7.00', app(StatusText::class)->summary(StudySnapshot::read()));
    }

    public function test_the_snapshot_carries_disk_db_and_the_last_backup(): void
    {
        Cache::forever('study.backup.last', ['at' => 1_700_000_000, 'path' => '/x/study.sqlite', 'bytes' => 2048]);

        $snapshot = StudySnapshot::read();

        $this->assertGreaterThan(0, $snapshot->freeBytes);
        $this->assertSame(['at' => 1_700_000_000, 'path' => '/x/study.sqlite', 'bytes' => 2048], $snapshot->backup);
    }

    public function test_the_standstill_threshold_is_twenty_minutes_above_the_longest_backoff(): void
    {
        $this->travelTo('2026-11-16 10:00:00');
        $this->assertSame(20, config('study.stale_after_minutes'));
        $run = $this->cell(spoken: 1);
        JobLog::query()->update(['finished_at' => now()->subMinutes(19)]);
        $this->assertFalse(StudySnapshot::read()->standstill());

        JobLog::query()->update(['finished_at' => now()->subMinutes(21)]);
        $this->assertTrue(StudySnapshot::read()->standstill());
    }

    public function test_runs_that_are_all_parked_make_no_standstill_but_one_waiting_run_does(): void
    {
        $this->travelTo('2026-11-16 10:00:00');
        $a = $this->cell(spoken: 0);
        $b = $this->cell(spoken: 0);
        $this->jobRow($a->id, 3600);
        $this->jobRow($b->id, 3600);

        $this->assertFalse(StudySnapshot::read()->standstill(), 'parked runs wait by design');

        DB::table('jobs')->where('payload', 'like', '%i:'.$b->id.';%')->update(['available_at' => now()->timestamp]);

        $this->assertTrue(StudySnapshot::read()->standstill());
    }

    public function test_a_run_without_a_job_row_is_not_parked(): void
    {
        $this->cell(spoken: 0);

        $this->assertTrue(StudySnapshot::read()->standstill());
    }

    private function promptLog(Project $run, string $model, int $in, int $out): void
    {
        $job = JobLog::where('project_id', $run->id)->first();
        PromptLog::create(['job_log_id' => $job->id, 'model' => $model, 'prompt' => 'p', 'response' => 'r', 'tokens_in' => $in, 'tokens_out' => $out]);
    }

    private function jobRow(int $projectId, int $availableIn): void
    {
        DB::table('jobs')->insert([
            'queue' => 'study', 'attempts' => 0, 'reserved_at' => null,
            'available_at' => now()->addSeconds($availableIn)->timestamp, 'created_at' => now()->timestamp,
            'payload' => '{"data":{"command":"O:28:\"App\\\\Jobs\\\\RunStudyProject\":1:{s:9:\"projectId\";i:'.$projectId.';}"}}',
        ]);
    }
}

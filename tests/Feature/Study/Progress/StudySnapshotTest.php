<?php

namespace Tests\Feature\Study\Progress;

use App\Models\JobLog;
use App\Models\StudyEvent;
use App\Services\Study\Control\BatchFeed;
use App\Services\Study\Control\GiveUp;
use App\Services\Study\Control\PauseFlag;
use App\Services\Study\Progress\StudySnapshot;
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

    public function test_without_runs_it_is_neither_finished_nor_stalled(): void
    {
        $snapshot = StudySnapshot::read();

        $this->assertFalse($snapshot->finished());
        $this->assertFalse($snapshot->standstill());
        $this->assertSame(0, $snapshot->remaining());
        $this->assertFalse($snapshot->paused);
    }

    public function test_it_reads_remaining_turns_and_takes_the_standstill_from_the_progress_rule(): void
    {
        $this->cell(spoken: 1);
        $this->cell(spoken: 0);

        $snapshot = StudySnapshot::read();

        $this->assertSame(3, $snapshot->remaining());
        $this->assertSame($snapshot->progress['stale'], $snapshot->standstill());
        $this->assertFalse($snapshot->finished());
    }

    public function test_the_study_is_finished_when_every_run_is_done(): void
    {
        $this->cell(spoken: 2);

        $this->assertTrue(StudySnapshot::read()->finished());
    }

    public function test_it_carries_pause_worker_signal_and_the_ten_latest_events(): void
    {
        $this->travelTo('2026-11-16 10:00:00');
        app(PauseFlag::class)->pause();
        Cache::put('study.worker.seen', now()->subSeconds(30)->timestamp);
        foreach (range(1, 12) as $i) {
            StudyEvent::create(['kind' => 'manual', 'level' => 'info', 'message' => "event {$i}"]);
        }

        $snapshot = StudySnapshot::read();

        $this->assertTrue($snapshot->paused);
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

    public function test_the_snapshot_carries_the_free_disk(): void
    {
        $snapshot = StudySnapshot::read();

        $this->assertGreaterThan(0, $snapshot->freeBytes);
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
        $this->travel(21)->minutes();

        $this->assertTrue(StudySnapshot::read()->standstill());
    }

    public function test_a_started_run_without_a_job_row_is_a_standstill(): void
    {
        $this->travelTo('2026-11-16 10:00:00');
        $this->cell(spoken: 1);
        $this->travel(21)->minutes();

        $this->assertTrue(StudySnapshot::read()->standstill());
        $this->assertFalse(StudySnapshot::read()->progress['halted']);
    }

    public function test_untouched_runs_nobody_queued_are_a_halt_and_no_standstill_unless_a_feed_runs(): void
    {
        $this->travelTo('2026-11-16 10:00:00');
        $this->cell(spoken: 2);
        $this->cell(spoken: 0);
        $this->travel(1)->hours();

        $this->assertFalse(StudySnapshot::read()->standstill());
        $this->assertTrue(StudySnapshot::read()->progress['halted']);

        app(BatchFeed::class)->start('main', 'S01', null);

        $this->assertFalse(StudySnapshot::read()->standstill(), 'a fresh start has not had time for a turn');
        $this->travel(21)->minutes();
        $this->assertTrue(StudySnapshot::read()->standstill());
        $this->assertFalse(StudySnapshot::read()->progress['halted']);
    }

    public function test_a_feed_of_another_study_does_not_turn_a_halt_into_a_standstill(): void
    {
        $this->travelTo('2026-11-16 10:00:00');
        $this->cell(spoken: 0);
        app(BatchFeed::class)->start('mini', 'S01', null);
        $this->travel(1)->hours();

        $this->assertTrue(StudySnapshot::read('main')->progress['halted']);
        $this->assertFalse(StudySnapshot::read('main')->standstill());
        $this->assertTrue(StudySnapshot::read()->standstill(), 'the watcher still sees that the feed makes no turns');
    }

    public function test_a_run_that_only_failed_and_lost_its_job_row_is_a_standstill(): void
    {
        $this->travelTo('2026-11-16 10:00:00');
        $run = $this->cell(spoken: 0);
        JobLog::create(['job_class' => 'x', 'project_id' => $run->id, 'status' => 'failed', 'started_at' => now(), 'finished_at' => now(), 'turn_index' => 1]);
        $this->travel(21)->minutes();

        $this->assertTrue(StudySnapshot::read()->standstill());
    }

    public function test_a_parked_run_is_no_standstill_until_its_grace_period_after_the_park_is_over(): void
    {
        $this->travelTo('2026-11-16 10:00:00');
        $run = $this->cell(spoken: 1);
        $this->jobRow($run->id, 3600);

        foreach ([46 => false, 61 => false, 82 => true] as $minute => $standstill) {
            $this->travelTo('2026-11-16 10:00:00');
            $this->travel($minute)->minutes();
            $this->assertSame($standstill, StudySnapshot::read()->standstill(), "minute {$minute}");
        }
    }

    public function test_a_run_continued_after_a_halt_gets_the_grace_period(): void
    {
        $this->travelTo('2026-11-16 10:00:00');
        $run = $this->cell(spoken: 1);
        $this->travel(5)->hours();
        $this->jobRow($run->id, 0);

        $this->assertFalse(StudySnapshot::read()->standstill());

        $this->travel(21)->minutes();

        $this->assertTrue(StudySnapshot::read()->standstill());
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

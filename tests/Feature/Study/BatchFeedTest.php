<?php

namespace Tests\Feature\Study;

use App\Jobs\RunStudyProject;
use App\Models\Project;
use App\Models\StudyEvent;
use App\Services\Study\Control\BatchFeed;
use App\Services\Study\Control\GiveUp;
use App\Services\Study\Control\PauseFlag;
use App\Services\Study\Planning\BatchSelection;
use App\Services\Study\Studies\MainStudy;
use App\Services\Study\Studies\Studies;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class BatchFeedTest extends TestCase
{
    use BuildsStudyCells;
    use RefreshDatabase;
    use UsesTemporaryPauseFile;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
    }

    public function test_start_queues_only_the_lowest_batch_with_open_runs(): void
    {
        $done = $this->makeRun('S01', spoken: 2);
        $first = [$this->makeRun('S02'), $this->makeRun('S02')];
        $this->makeRun('S03');

        $this->artisan('study:queue', ['study' => 'main', '--shuffle' => true])->assertSuccessful();

        $this->assertSame(array_map(fn (Project $p) => $p->id, $first), $this->pushedIds(sorted: true));
        $this->assertNotContains($done->id, $this->pushedIds());
        $this->assertSame(
            ['study' => 'main', 'batch' => 'S02', 'shuffle' => true],
            array_intersect_key(app(BatchFeed::class)->state(), array_flip(['study', 'batch', 'shuffle'])),
        );
    }

    public function test_the_named_study_is_fed(): void
    {
        $main = $this->makeRun('S01');
        $mini = $this->makeRun('S01', study: 'mini');

        $this->artisan('study:queue', ['study' => 'mini'])->assertSuccessful();
        $this->assertSame([$mini->id], $this->pushedIds());
        $this->assertSame('mini', app(BatchFeed::class)->state()['study']);

        app(BatchFeed::class)->stop();
        Queue::fake();
        $this->artisan('study:queue', ['study' => 'main'])->assertSuccessful();
        $this->assertSame([$main->id], $this->pushedIds());
    }

    public function test_a_study_refuses_project_ids_and_a_group(): void
    {
        $project = $this->makeRun('S01');

        $this->artisan('study:queue', ['study' => 'main', '--project' => [$project->id]])->assertFailed();
        $this->artisan('study:queue', ['study' => 'main', '--group' => 1])->assertFailed();
        Queue::assertNothingPushed();
    }

    public function test_batches_without_a_study_fail(): void
    {
        $project = $this->makeRun('S01');

        $this->artisan('study:queue', ['--project' => [$project->id], '--batches' => 'S01'])->assertFailed();

        Queue::assertNothingPushed();
    }

    /** --batches feeds the chosen batches and no others: S01 is open but not selected, the feed ends after S03. */
    public function test_batches_restrict_the_feed_to_the_selection(): void
    {
        $skipped = $this->makeRun('S01');
        $second = $this->makeRun('S02');
        $unselected = $this->makeRun('S02b');
        $third = $this->makeRun('S03');
        $this->artisan('study:queue', ['study' => 'main', '--batches' => 'S02-S03'])->assertSuccessful();

        $this->assertSame([$second->id], $this->pushedIds());
        $this->assertSame(['S02', 'S03'], BatchSelection::parse(Studies::find('main'), 'S02-S03'));
        $this->assertSame(['S02', 'S03'], app(BatchFeed::class)->state()['batches']);
        $this->jobRow($second->id, availableIn: 3600);
        Queue::fake();

        $this->artisan('study:feed')->assertSuccessful();

        $this->assertSame([$third->id], $this->pushedIds());
        $this->assertSame('S03', app(BatchFeed::class)->state()['batch']);
        $this->jobRow($third->id, availableIn: 3600);
        Queue::fake();

        $this->artisan('study:feed')->assertSuccessful();

        Queue::assertNothingPushed();
        $this->assertNull(app(BatchFeed::class)->state());
        $this->assertSame(1, StudyEvent::where('kind', 'feed_done')->count());
        $this->assertNotContains($skipped->id, $this->pushedIds());
        $this->assertNotContains($unselected->id, $this->pushedIds());
    }

    public function test_a_bad_batch_selection_starts_no_feed(): void
    {
        $this->makeRun('S01');

        $this->artisan('study:queue', ['study' => 'main', '--batches' => 'S99'])->assertFailed();
        $this->artisan('study:queue', ['study' => 'main', '--batches' => 'S03-S01'])->assertFailed();

        Queue::assertNothingPushed();
        $this->assertNull(app(BatchFeed::class)->state());
    }

    /** A feed file written before batches existed names the batch `scenario`. */
    public function test_a_legacy_feed_file_reads_scenario_as_batch(): void
    {
        file_put_contents(config('study.feed_file'), '{"study":"main","scenario":"S04","order_seed":"x","started_at":"now"}');

        $state = app(BatchFeed::class)->state();

        $this->assertSame(['main', 'S04', null, false], [$state['study'], $state['batch'], $state['batches'], $state['shuffle']]);
        $this->assertArrayNotHasKey('scenario', $state);
    }

    /** A run of the current or an earlier batch without any job row lost its chain: queued again, no advance. */
    public function test_open_runs_without_a_job_row_are_requeued_before_advancing(): void
    {
        $early = $this->makeRun('S01');
        $current = $this->makeRun('S02');
        $this->makeRun('S03');
        $this->artisan('study:queue', ['study' => 'main'])->assertSuccessful();
        app(BatchFeed::class)->advance('S02');
        Queue::fake();
        $this->jobRow($early->id, availableIn: 3600); // parked, has a row

        $this->artisan('study:feed')->assertSuccessful();

        $this->assertSame([$current->id], $this->pushedIds());
        $this->assertSame('S02', app(BatchFeed::class)->state()['batch']);
        $event = StudyEvent::where('kind', 'feed_requeued')->sole();
        $this->assertSame('warn', $event->level);
        $this->assertStringContainsString((string) $current->id, $event->message);
        $this->assertSame(0, StudyEvent::where('kind', 'batch_done')->count());
    }

    public function test_a_corrupt_feed_file_reads_as_no_feed(): void
    {
        file_put_contents(config('study.feed_file'), '{"wave":"x"');

        $this->assertNull(app(BatchFeed::class)->state());

        file_put_contents(config('study.feed_file'), '{"wave":"1","batch":"S01","order_seed":null,"started_at":"now"}');

        $this->assertNull(app(BatchFeed::class)->state());
    }

    public function test_other_studies_and_superseded_runs_are_left_out(): void
    {
        $this->makeRun('S01', study: 'mini');
        $open = $this->makeRun('S01');
        app(GiveUp::class)->mark($this->makeRun('S01'));

        $this->artisan('study:queue', ['study' => 'main'])->assertSuccessful();

        $this->assertSame([$open->id], $this->pushedIds());
    }

    public function test_a_study_without_any_run_fails(): void
    {
        $this->artisan('study:queue', ['study' => 'main'])->assertFailed();

        Queue::assertNothingPushed();
        $this->assertNull(app(BatchFeed::class)->state());
    }

    public function test_an_unknown_study_or_one_without_open_runs_starts_no_feed(): void
    {
        $this->makeRun('S01', spoken: 2);
        $this->artisan('study:queue', ['study' => 'X'])->assertFailed();
        $this->artisan('study:queue', ['study' => 'main'])->assertFailed();

        $this->assertNull(app(BatchFeed::class)->state());
    }

    public function test_the_feed_waits_while_the_batch_has_an_available_job_row(): void
    {
        [$a, $b, $next] = $this->startedWithTwoBatches();
        $this->jobRow($a->id, availableIn: 0);
        $this->jobRow($b->id, availableIn: 3600);

        $this->artisan('study:feed')->assertSuccessful();

        $this->assertCount(2, $this->pushedIds()); // only the start
        $this->assertNotContains($next->id, $this->pushedIds());
        $this->assertSame('S01', app(BatchFeed::class)->state()['batch']);
    }

    public function test_the_feed_waits_while_a_run_of_the_batch_is_reserved(): void
    {
        [$a, , $next] = $this->startedWithTwoBatches();
        $this->jobRow($a->id, availableIn: 3600, reserved: true);

        $this->artisan('study:feed')->assertSuccessful();

        $this->assertCount(2, $this->pushedIds());
        $this->assertNotContains($next->id, $this->pushedIds());
    }

    /** A backoff waits at most 15 minutes: that run is still busy, not parked. */
    public function test_the_feed_waits_while_a_run_of_the_batch_backs_off(): void
    {
        [$a, , $next] = $this->startedWithTwoBatches();
        $this->jobRow($a->id, availableIn: 900);

        $this->artisan('study:feed')->assertSuccessful();

        $this->assertCount(2, $this->pushedIds());
        $this->assertNotContains($next->id, $this->pushedIds());
        $this->assertSame('S01', app(BatchFeed::class)->state()['batch']);
    }

    public function test_a_row_of_another_batch_does_not_hold_the_feed(): void
    {
        [$a, $b] = $this->startedWithTwoBatches();
        $this->jobRow($a->id, availableIn: 3600);
        $this->jobRow($b->id, availableIn: 3600);
        $other = $this->makeRun('S03');
        $this->jobRow($other->id, availableIn: 0);

        $this->artisan('study:feed')->assertSuccessful();

        $this->assertSame('S02', app(BatchFeed::class)->state()['batch']);
    }

    public function test_the_feed_advances_when_only_parked_runs_remain(): void
    {
        [$a, $b, $next] = $this->startedWithTwoBatches();
        $this->jobRow($a->id, availableIn: 3600); // parked
        $this->jobRow($b->id, availableIn: 3600);

        $this->artisan('study:feed')->assertSuccessful();

        $this->assertSame([$a->id, $b->id, $next->id], $this->pushedIds());
        $this->assertSame('S02', app(BatchFeed::class)->state()['batch']);
        $event = StudyEvent::where('kind', 'batch_done')->sole();
        $this->assertSame('info', $event->level);
        $this->assertStringContainsString('S01', $event->message);
        $this->assertStringContainsString('S02', $event->message);
    }

    public function test_the_feed_keeps_the_random_order_when_it_advances(): void
    {
        $first = $this->makeRun('S01');
        $ids = collect(range(1, 12))->map(fn () => $this->makeRun('S02')->id)->all();
        $this->artisan('study:queue', ['study' => 'main', '--shuffle' => true])->assertSuccessful();
        $this->jobRow($first->id, availableIn: 3600);
        Queue::fake();

        $this->artisan('study:feed')->assertSuccessful();

        $order = $this->pushedIds();
        $this->assertEqualsCanonicalizing($ids, $order);
        $this->assertNotSame($ids, $order);
    }

    public function test_the_feed_skips_batches_without_open_runs(): void
    {
        $first = $this->makeRun('S01');
        $this->makeRun('S02', spoken: 2);
        $third = $this->makeRun('S03');
        $this->artisan('study:queue', ['study' => 'main'])->assertSuccessful();
        $this->jobRow($first->id, availableIn: 3600);
        Queue::fake();

        $this->artisan('study:feed')->assertSuccessful();

        $this->assertSame([$third->id], $this->pushedIds());
        $this->assertSame('S03', app(BatchFeed::class)->state()['batch']);
    }

    public function test_the_feed_stops_after_the_last_batch(): void
    {
        $only = $this->makeRun('S01');
        $this->artisan('study:queue', ['study' => 'main'])->assertSuccessful();
        $this->jobRow($only->id, availableIn: 3600);
        Queue::fake();

        $this->artisan('study:feed')->assertSuccessful();

        Queue::assertNothingPushed();
        $this->assertNull(app(BatchFeed::class)->state());
        $this->assertSame(1, StudyEvent::where('kind', 'feed_done')->count());
        $this->assertSame(0, StudyEvent::where('message', 'like', 'Feed stopped by%')->count(), 'the tick ends a done feed, nobody did');
    }

    public function test_starting_by_hand_from_the_console_logs_one_manual_event(): void
    {
        $this->makeRun('S01');

        $this->artisan('study:queue', ['study' => 'main'])->assertSuccessful();

        $event = StudyEvent::where('kind', 'manual')->sole();
        $this->assertStringContainsString('console', $event->message);
        $this->assertStringContainsString('Feed on study main started', $event->message);
    }

    public function test_stopping_by_hand_logs_one_manual_event_only_when_a_feed_was_active(): void
    {
        $this->artisan('study:feed', ['--stop' => true])->expectsOutputToContain('No feed was active')->assertSuccessful();
        $this->assertSame(0, StudyEvent::where('kind', 'manual')->count());

        app(BatchFeed::class)->start('main', 'S01');
        $this->artisan('study:feed', ['--stop' => true])->expectsOutputToContain('Feed stopped')->assertSuccessful();

        $event = StudyEvent::where('kind', 'manual')->sole();
        $this->assertStringContainsString('Feed stopped by console', $event->message);
        $this->assertNull(app(BatchFeed::class)->state());
    }

    public function test_the_feed_does_nothing_while_paused(): void
    {
        $this->startedWithTwoBatches();
        app(PauseFlag::class)->pause();

        $this->artisan('study:feed')->assertSuccessful();

        $this->assertSame('S01', app(BatchFeed::class)->state()['batch']);
        $this->assertSame(0, StudyEvent::where('kind', '!=', 'manual')->count());
    }

    public function test_without_a_feed_the_tick_does_nothing(): void
    {
        $this->makeRun('S01');

        $this->artisan('study:feed')->assertSuccessful();

        Queue::assertNothingPushed();
    }

    public function test_stop_ends_the_feed(): void
    {
        $this->startedWithTwoBatches();

        $this->artisan('study:feed', ['--stop' => true])->expectsOutputToContain('Feed stopped')->assertSuccessful();

        $this->assertNull(app(BatchFeed::class)->state());
        $this->artisan('study:feed', ['--stop' => true])->expectsOutputToContain('No feed was active')->assertSuccessful();
    }

    public function test_status_prints_the_state(): void
    {
        $this->artisan('study:feed', ['--status' => true])->expectsOutputToContain('No feed active')->assertSuccessful();

        $this->startedWithTwoBatches();

        $this->artisan('study:feed', ['--status' => true])->expectsOutputToContain('batch S01')->assertSuccessful();
    }

    /** With --project study:queue queues every named run, whatever its batch. */
    public function test_study_queue_with_project_ignores_batches(): void
    {
        $a = $this->makeRun('S01');
        $b = $this->makeRun('S02');

        $this->artisan('study:queue', ['--project' => [$a->id, $b->id]])->assertSuccessful();

        Queue::assertPushed(RunStudyProject::class, 2);
        $this->assertNull(app(BatchFeed::class)->state());
    }

    /** The study owns the order: ['B', 'A'] feeds B first, and "earlier" means earlier in that list, not in sort order. */
    public function test_the_feed_follows_the_batch_order_of_the_study(): void
    {
        $this->registerOrderedStudy();
        $a = $this->makeRun('A', study: 'ordered');
        $b = $this->makeRun('B', study: 'ordered');

        $this->artisan('study:queue', ['study' => 'ordered'])->assertSuccessful();

        $this->assertSame([$b->id], $this->pushedIds());
        $this->assertSame('B', app(BatchFeed::class)->state()['batch']);

        // B is current, A comes later: a run of A without a job row is no orphan
        Queue::fake();
        $this->jobRow($b->id, availableIn: 3600);
        $this->artisan('study:feed')->assertSuccessful();
        $this->assertSame([$a->id], $this->pushedIds());
        $this->assertSame('A', app(BatchFeed::class)->state()['batch']);
        $this->assertSame(0, StudyEvent::where('kind', 'feed_requeued')->count());
    }

    public function test_orphans_are_requeued_by_the_batch_order_of_the_study(): void
    {
        $this->registerOrderedStudy();
        $a = $this->makeRun('A', study: 'ordered');
        $b = $this->makeRun('B', study: 'ordered');
        $this->artisan('study:queue', ['study' => 'ordered'])->assertSuccessful();
        app(BatchFeed::class)->advance('A');
        Queue::fake();
        $this->jobRow($a->id, availableIn: 3600);

        $this->artisan('study:feed')->assertSuccessful();

        $this->assertSame([$b->id], $this->pushedIds(), 'B is earlier than A in the study, so its orphan is requeued');
        $this->assertSame('A', app(BatchFeed::class)->state()['batch']);
    }

    private function registerOrderedStudy(): void
    {
        $study = new class extends MainStudy
        {
            public function name(): string
            {
                return 'ordered';
            }

            public function batches(): array
            {
                return ['B', 'A'];
            }
        };

        config(['study.studies' => [$study::class]]);
        $this->app->instance($study::class, $study);
    }

    /** @return array{0: Project, 1: Project, 2: Project} two runs of S01 (started), one of S02 */
    private function startedWithTwoBatches(): array
    {
        $a = $this->makeRun('S01');
        $b = $this->makeRun('S01');
        $next = $this->makeRun('S02');
        $this->artisan('study:queue', ['study' => 'main'])->assertSuccessful();

        return [$a, $b, $next];
    }

    private function makeRun(string $batch, int $spoken = 0, string $study = 'main'): Project
    {
        $project = Project::factory()->create(['turn_budget' => 2]);

        foreach (['study' => $study, 'batch' => $batch] as $category => $name) {
            $value = $this->value(config("study.tags.{$category}"), $name);
            $project->setTag($this->categories[config("study.tags.{$category}")], $value);
        }

        for ($turn = 1; $turn <= $spoken; $turn++) {
            $this->spokenTurn($project, $turn);
        }

        return $project;
    }

    /** @return list<int> */
    private function pushedIds(bool $sorted = false): array
    {
        $ids = Queue::pushed(RunStudyProject::class)->map(fn (RunStudyProject $job) => $job->projectId)->values()->all();
        $sorted && sort($ids);

        return $ids;
    }

    /** What the database queue writes, which Queue::fake() does not. */
    private function jobRow(int $projectId, int $availableIn, bool $reserved = false): void
    {
        DB::table('jobs')->insert([
            'queue' => 'study', 'attempts' => 0, 'reserved_at' => $reserved ? now()->timestamp : null,
            'available_at' => now()->addSeconds($availableIn)->timestamp, 'created_at' => now()->timestamp,
            'payload' => '{"data":{"command":"O:28:\"App\\\\Jobs\\\\RunStudyProject\":1:{s:9:\"projectId\";i:'.$projectId.';}"}}',
        ]);
    }
}

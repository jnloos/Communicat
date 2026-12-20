<?php

namespace Tests\Feature\Study;

use App\Jobs\RunStudyProject;
use App\Models\Project;
use App\Models\StudyEvent;
use App\Services\Study\Control\GiveUp;
use App\Services\Study\Control\PauseFlag;
use App\Services\Study\Control\ScenarioFeed;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class ScenarioFeedTest extends TestCase
{
    use BuildsStudyCells;
    use RefreshDatabase;
    use UsesTemporaryPauseFile;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
    }

    public function test_start_queues_only_the_lowest_scenario_with_open_runs(): void
    {
        $done = $this->makeRun('S01', spoken: 2);
        $first = [$this->makeRun('S02'), $this->makeRun('S02')];
        $this->makeRun('S03');

        $this->artisan('study:queue', ['--by-scenario' => true, '--order-seed' => 'x'])->assertSuccessful();

        $this->assertSame(array_map(fn (Project $p) => $p->id, $first), $this->pushedIds(sorted: true));
        $this->assertNotContains($done->id, $this->pushedIds());
        $this->assertSame(
            ['study' => 'T', 'scenario' => 'S02', 'order_seed' => 'x'],
            array_intersect_key(app(ScenarioFeed::class)->state(), array_flip(['study', 'scenario', 'order_seed'])),
        );
    }

    /** Without --study the feed takes the newest study: the study tag of the highest project id. */
    public function test_the_newest_study_is_fed_unless_study_names_another(): void
    {
        $older = $this->makeRun('S01');
        $newer = $this->makeRun('S01', study: 'U');

        $this->artisan('study:queue', ['--by-scenario' => true])->assertSuccessful();
        $this->assertSame([$newer->id], $this->pushedIds());
        $this->assertSame('U', app(ScenarioFeed::class)->state()['study']);

        app(ScenarioFeed::class)->stop();
        Queue::fake();
        $this->artisan('study:queue', ['--by-scenario' => true, '--study' => 'T'])->assertSuccessful();
        $this->assertSame([$older->id], $this->pushedIds());
    }

    public function test_by_scenario_refuses_project_ids_and_a_group(): void
    {
        $project = $this->makeRun('S01');

        $this->artisan('study:queue', ['projects' => [$project->id], '--by-scenario' => true])->assertFailed();
        $this->artisan('study:queue', ['--group' => 1, '--by-scenario' => true])->assertFailed();
        Queue::assertNothingPushed();
    }

    public function test_study_without_by_scenario_fails(): void
    {
        $project = $this->makeRun('S01');

        $this->artisan('study:queue', ['projects' => [$project->id], '--study' => 'T'])->assertFailed();

        Queue::assertNothingPushed();
    }

    /** A run of the current or an earlier scenario without any job row lost its chain: queued again, no advance. */
    public function test_open_runs_without_a_job_row_are_requeued_before_advancing(): void
    {
        $early = $this->makeRun('S01');
        $current = $this->makeRun('S02');
        $this->makeRun('S03');
        $this->artisan('study:queue', ['--by-scenario' => true])->assertSuccessful();
        app(ScenarioFeed::class)->advance('S02');
        Queue::fake();
        $this->jobRow($early->id, availableIn: 3600); // parked, has a row

        $this->artisan('study:feed')->assertSuccessful();

        $this->assertSame([$current->id], $this->pushedIds());
        $this->assertSame('S02', app(ScenarioFeed::class)->state()['scenario']);
        $event = StudyEvent::where('kind', 'feed_requeued')->sole();
        $this->assertSame('warn', $event->level);
        $this->assertStringContainsString((string) $current->id, $event->message);
        $this->assertSame(0, StudyEvent::where('kind', 'scenario_done')->count());
    }

    public function test_a_corrupt_feed_file_reads_as_no_feed(): void
    {
        file_put_contents(config('study.feed_file'), '{"wave":"x"');

        $this->assertNull(app(ScenarioFeed::class)->state());

        file_put_contents(config('study.feed_file'), '{"wave":"1","scenario":"S01","order_seed":null,"started_at":"now"}');

        $this->assertNull(app(ScenarioFeed::class)->state());
    }

    public function test_other_studies_and_superseded_runs_are_left_out(): void
    {
        $this->makeRun('S01', study: 'OLD');
        $open = $this->makeRun('S01');
        app(GiveUp::class)->mark($this->makeRun('S01'));

        $this->artisan('study:queue', ['--by-scenario' => true])->assertSuccessful();

        $this->assertSame([$open->id], $this->pushedIds());
    }

    public function test_by_scenario_without_any_study_run_fails(): void
    {
        $this->artisan('study:queue', ['--by-scenario' => true])->assertFailed();

        Queue::assertNothingPushed();
        $this->assertNull(app(ScenarioFeed::class)->state());
    }

    public function test_an_unknown_study_or_one_without_open_runs_starts_no_feed(): void
    {
        $this->makeRun('S01', spoken: 2);
        $this->artisan('study:queue', ['--study' => 'X', '--by-scenario' => true])->assertFailed();
        $this->artisan('study:queue', ['--by-scenario' => true])->assertFailed();

        $this->assertNull(app(ScenarioFeed::class)->state());
    }

    public function test_the_feed_waits_while_the_scenario_has_an_available_job_row(): void
    {
        [$a, $b, $next] = $this->startedWithTwoScenarios();
        $this->jobRow($a->id, availableIn: 0);
        $this->jobRow($b->id, availableIn: 3600);

        $this->artisan('study:feed')->assertSuccessful();

        $this->assertCount(2, $this->pushedIds()); // only the start
        $this->assertNotContains($next->id, $this->pushedIds());
        $this->assertSame('S01', app(ScenarioFeed::class)->state()['scenario']);
    }

    public function test_the_feed_waits_while_a_run_of_the_scenario_is_reserved(): void
    {
        [$a, , $next] = $this->startedWithTwoScenarios();
        $this->jobRow($a->id, availableIn: 3600, reserved: true);

        $this->artisan('study:feed')->assertSuccessful();

        $this->assertCount(2, $this->pushedIds());
        $this->assertNotContains($next->id, $this->pushedIds());
    }

    /** A backoff waits at most 15 minutes: that run is still busy, not parked. */
    public function test_the_feed_waits_while_a_run_of_the_scenario_backs_off(): void
    {
        [$a, , $next] = $this->startedWithTwoScenarios();
        $this->jobRow($a->id, availableIn: 900);

        $this->artisan('study:feed')->assertSuccessful();

        $this->assertCount(2, $this->pushedIds());
        $this->assertNotContains($next->id, $this->pushedIds());
        $this->assertSame('S01', app(ScenarioFeed::class)->state()['scenario']);
    }

    public function test_a_row_of_another_scenario_does_not_hold_the_feed(): void
    {
        [$a, $b] = $this->startedWithTwoScenarios();
        $this->jobRow($a->id, availableIn: 3600);
        $this->jobRow($b->id, availableIn: 3600);
        $other = $this->makeRun('S03');
        $this->jobRow($other->id, availableIn: 0);

        $this->artisan('study:feed')->assertSuccessful();

        $this->assertSame('S02', app(ScenarioFeed::class)->state()['scenario']);
    }

    public function test_the_feed_advances_when_only_parked_runs_remain(): void
    {
        [$a, $b, $next] = $this->startedWithTwoScenarios();
        $this->jobRow($a->id, availableIn: 3600); // parked
        $this->jobRow($b->id, availableIn: 3600);

        $this->artisan('study:feed')->assertSuccessful();

        $this->assertSame([$a->id, $b->id, $next->id], $this->pushedIds());
        $this->assertSame('S02', app(ScenarioFeed::class)->state()['scenario']);
        $event = StudyEvent::where('kind', 'scenario_done')->sole();
        $this->assertSame('info', $event->level);
        $this->assertStringContainsString('S01', $event->message);
        $this->assertStringContainsString('S02', $event->message);
    }

    public function test_the_feed_keeps_the_order_seed_when_it_advances(): void
    {
        $first = $this->makeRun('S01');
        $ids = collect(range(1, 12))->map(fn () => $this->makeRun('S02')->id)->all();
        $this->artisan('study:queue', ['--by-scenario' => true, '--order-seed' => '7'])->assertSuccessful();
        $this->jobRow($first->id, availableIn: 3600);
        Queue::fake();

        $this->artisan('study:feed')->assertSuccessful();

        $order = $this->pushedIds();
        $this->assertEqualsCanonicalizing($ids, $order);
        $this->assertNotSame($ids, $order);
    }

    public function test_the_feed_skips_scenarios_without_open_runs(): void
    {
        $first = $this->makeRun('S01');
        $this->makeRun('S02', spoken: 2);
        $third = $this->makeRun('S03');
        $this->artisan('study:queue', ['--by-scenario' => true])->assertSuccessful();
        $this->jobRow($first->id, availableIn: 3600);
        Queue::fake();

        $this->artisan('study:feed')->assertSuccessful();

        $this->assertSame([$third->id], $this->pushedIds());
        $this->assertSame('S03', app(ScenarioFeed::class)->state()['scenario']);
    }

    public function test_the_feed_stops_after_the_last_scenario(): void
    {
        $only = $this->makeRun('S01');
        $this->artisan('study:queue', ['--by-scenario' => true])->assertSuccessful();
        $this->jobRow($only->id, availableIn: 3600);
        Queue::fake();

        $this->artisan('study:feed')->assertSuccessful();

        Queue::assertNothingPushed();
        $this->assertNull(app(ScenarioFeed::class)->state());
        $this->assertSame(1, StudyEvent::where('kind', 'feed_done')->count());
        $this->assertSame(0, StudyEvent::where('message', 'like', 'Feed stopped by%')->count(), 'the tick ends a done feed, nobody did');
    }

    public function test_starting_by_hand_from_the_console_logs_one_manual_event(): void
    {
        $this->makeRun('S01');

        $this->artisan('study:queue', ['--by-scenario' => true])->assertSuccessful();

        $event = StudyEvent::where('kind', 'manual')->sole();
        $this->assertStringContainsString('console', $event->message);
        $this->assertStringContainsString('Feed on study T started', $event->message);
    }

    public function test_stopping_by_hand_logs_one_manual_event_only_when_a_feed_was_active(): void
    {
        $this->artisan('study:feed', ['--stop' => true])->expectsOutputToContain('No feed was active')->assertSuccessful();
        $this->assertSame(0, StudyEvent::where('kind', 'manual')->count());

        app(ScenarioFeed::class)->start('T', 'S01', null);
        $this->artisan('study:feed', ['--stop' => true])->expectsOutputToContain('Feed stopped')->assertSuccessful();

        $event = StudyEvent::where('kind', 'manual')->sole();
        $this->assertStringContainsString('Feed stopped by console', $event->message);
        $this->assertNull(app(ScenarioFeed::class)->state());
    }

    public function test_the_feed_does_nothing_while_paused(): void
    {
        $this->startedWithTwoScenarios();
        app(PauseFlag::class)->pause();

        $this->artisan('study:feed')->assertSuccessful();

        $this->assertSame('S01', app(ScenarioFeed::class)->state()['scenario']);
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
        $this->startedWithTwoScenarios();

        $this->artisan('study:feed', ['--stop' => true])->expectsOutputToContain('Feed stopped')->assertSuccessful();

        $this->assertNull(app(ScenarioFeed::class)->state());
        $this->artisan('study:feed', ['--stop' => true])->expectsOutputToContain('No feed was active')->assertSuccessful();
    }

    public function test_status_prints_the_state(): void
    {
        $this->artisan('study:feed', ['--status' => true])->expectsOutputToContain('No feed active')->assertSuccessful();

        $this->startedWithTwoScenarios();

        $this->artisan('study:feed', ['--status' => true])->expectsOutputToContain('scenario S01')->assertSuccessful();
    }

    /** Without --by-scenario study:queue queues every named run, whatever its scenario. */
    public function test_study_queue_without_by_scenario_ignores_scenarios(): void
    {
        $a = $this->makeRun('S01');
        $b = $this->makeRun('S02');

        $this->artisan('study:queue', ['projects' => [$a->id, $b->id]])->assertSuccessful();

        Queue::assertPushed(RunStudyProject::class, 2);
        $this->assertNull(app(ScenarioFeed::class)->state());
    }

    /** @return array{0: Project, 1: Project, 2: Project} two runs of S01 (started), one of S02 */
    private function startedWithTwoScenarios(): array
    {
        $a = $this->makeRun('S01');
        $b = $this->makeRun('S01');
        $next = $this->makeRun('S02');
        $this->artisan('study:queue', ['--by-scenario' => true])->assertSuccessful();

        return [$a, $b, $next];
    }

    private function makeRun(string $scenario, int $spoken = 0, string $study = 'T'): Project
    {
        $project = Project::factory()->create(['turn_budget' => 2]);

        foreach (['study' => $study, 'scenario' => $scenario] as $category => $name) {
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

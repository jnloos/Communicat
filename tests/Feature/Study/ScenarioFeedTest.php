<?php

namespace Tests\Feature\Study;

use App\Discussion\Metrics\SpokenTurns;
use App\Jobs\RunStudyProject;
use App\Models\Project;
use App\Models\StudyEvent;
use App\Models\StudyWave;
use App\Services\Study\Control\GiveUp;
use App\Services\Study\Control\OpenScenarios;
use App\Services\Study\Control\PauseFlag;
use App\Services\Study\Control\PauseSource;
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

    private StudyWave $wave;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        $this->wave = StudyWave::create([
            'study' => 'T', 'number' => 1, 'first_scenario' => 1, 'last_scenario' => 3,
            'manifest' => '{}', 'manifest_sha256' => str_repeat('a', 64), 'core_sha256' => str_repeat('b', 64),
        ]);
    }

    public function test_start_queues_only_the_lowest_scenario_with_open_runs(): void
    {
        $done = $this->makeRun('S01', spoken: 2);
        $first = [$this->makeRun('S02'), $this->makeRun('S02')];
        $this->makeRun('S03');

        $this->artisan('study:queue', ['--wave' => '1', '--by-scenario' => true, '--order-seed' => 'x'])->assertSuccessful();

        $this->assertSame(array_map(fn (Project $p) => $p->id, $first), $this->pushedIds(sorted: true));
        $this->assertNotContains($done->id, $this->pushedIds());
        $this->assertSame(
            ['wave' => $this->wave->id, 'scenario' => 'S02', 'order_seed' => 'x'],
            array_intersect_key(app(ScenarioFeed::class)->state(), array_flip(['wave', 'scenario', 'order_seed'])),
        );
    }

    /** Wave numbers repeat across studies: --wave means the number within the study of the newest wave. */
    public function test_the_wave_number_is_looked_up_in_the_newest_study(): void
    {
        $this->makeRun('S01');
        $newer = StudyWave::create([
            'study' => 'U', 'number' => 2, 'first_scenario' => 1, 'last_scenario' => 3,
            'manifest' => '{}', 'manifest_sha256' => str_repeat('a', 64), 'core_sha256' => str_repeat('b', 64),
        ]);

        $this->artisan('study:queue', ['--wave' => '1', '--by-scenario' => true])->assertFailed();
        $this->artisan('study:queue', ['--wave' => (string) $this->wave->id, '--by-scenario' => true])->assertFailed(); // an id is no number
        Queue::assertNothingPushed();
        $this->assertSame($newer->id, StudyWave::resolve('2')->id);
    }

    public function test_by_scenario_refuses_project_ids_and_a_group(): void
    {
        $project = $this->makeRun('S01');

        $this->artisan('study:queue', ['projects' => [$project->id], '--wave' => '1', '--by-scenario' => true])->assertFailed();
        $this->artisan('study:queue', ['--group' => 1, '--wave' => '1', '--by-scenario' => true])->assertFailed();
        Queue::assertNothingPushed();
    }

    public function test_wave_without_by_scenario_fails(): void
    {
        $project = $this->makeRun('S01');

        $this->artisan('study:queue', ['projects' => [$project->id], '--wave' => '1'])->assertFailed();

        Queue::assertNothingPushed();
    }

    public function test_a_failing_queue_call_starts_no_feed(): void
    {
        $this->makeRun('S01');
        $this->app->instance(OpenScenarios::class, $this->scenariosYielding(['S01', [999999]]));

        $this->artisan('study:queue', ['--wave' => '1', '--by-scenario' => true])->assertFailed();

        $this->assertNull(app(ScenarioFeed::class)->state());
    }

    public function test_a_failing_queue_call_does_not_advance_the_feed(): void
    {
        [$a, $b] = $this->startedWithTwoScenarios();
        $this->jobRow($a->id, availableIn: 3600);
        $this->jobRow($b->id, availableIn: 3600);
        $this->app->instance(OpenScenarios::class, $this->scenariosYielding(['S02', [999999]]));

        $this->artisan('study:feed')->assertFailed();

        $this->assertSame('S01', app(ScenarioFeed::class)->state()['scenario']);
        $this->assertSame(0, StudyEvent::count());
    }

    /** A run of the current or an earlier scenario without any job row lost its chain: queued again, no advance. */
    public function test_open_runs_without_a_job_row_are_requeued_before_advancing(): void
    {
        $early = $this->makeRun('S01');
        $current = $this->makeRun('S02');
        $this->makeRun('S03');
        $this->artisan('study:queue', ['--wave' => '1', '--by-scenario' => true])->assertSuccessful();
        app(ScenarioFeed::class)->advance('S02');
        Queue::fake();
        $this->jobRow($early->id, availableIn: 3600); // parked, has a row

        $this->artisan('study:feed')->assertSuccessful();

        $this->assertSame([$current->id], $this->pushedIds());
        $this->assertSame('S02', app(ScenarioFeed::class)->state()['scenario']);
        $event = StudyEvent::where('kind', 'feed_requeued')->sole();
        $this->assertSame('warn', $event->level);
        $this->assertStringContainsString((string) $current->id, $event->message);
        $this->assertSame(0, StudyEvent::where('kind', 'feed_scenario')->count());
    }

    public function test_a_corrupt_feed_file_reads_as_no_feed(): void
    {
        file_put_contents(config('study.feed_file'), '{"wave":"x"');

        $this->assertNull(app(ScenarioFeed::class)->state());

        file_put_contents(config('study.feed_file'), '{"wave":"1","scenario":"S01","order_seed":null,"started_at":"now"}');

        $this->assertNull(app(ScenarioFeed::class)->state());
    }

    public function test_other_waves_and_superseded_runs_are_left_out(): void
    {
        $open = $this->makeRun('S01');
        app(GiveUp::class)->mark($this->makeRun('S01'));
        $this->makeRun('S01', wave: '2');

        $this->artisan('study:queue', ['--wave' => '1', '--by-scenario' => true])->assertSuccessful();

        $this->assertSame([$open->id], $this->pushedIds());
    }

    public function test_by_scenario_without_a_wave_fails(): void
    {
        $this->makeRun('S01');

        $this->artisan('study:queue', ['--by-scenario' => true])->assertFailed();

        Queue::assertNothingPushed();
        $this->assertNull(app(ScenarioFeed::class)->state());
    }

    public function test_an_unknown_wave_or_a_wave_without_open_runs_starts_no_feed(): void
    {
        $this->artisan('study:queue', ['--wave' => '9', '--by-scenario' => true])->assertFailed();
        $this->makeRun('S01', spoken: 2);
        $this->artisan('study:queue', ['--wave' => '1', '--by-scenario' => true])->assertFailed();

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
        $event = StudyEvent::where('kind', 'feed_scenario')->sole();
        $this->assertSame('info', $event->level);
        $this->assertStringContainsString('S02', $event->message);
    }

    public function test_the_feed_keeps_the_order_seed_when_it_advances(): void
    {
        $first = $this->makeRun('S01');
        $ids = collect(range(1, 12))->map(fn () => $this->makeRun('S02')->id)->all();
        $this->artisan('study:queue', ['--wave' => '1', '--by-scenario' => true, '--order-seed' => '7'])->assertSuccessful();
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
        $this->artisan('study:queue', ['--wave' => '1', '--by-scenario' => true])->assertSuccessful();
        $this->jobRow($first->id, availableIn: 3600);
        Queue::fake();

        $this->artisan('study:feed')->assertSuccessful();

        $this->assertSame([$third->id], $this->pushedIds());
        $this->assertSame('S03', app(ScenarioFeed::class)->state()['scenario']);
    }

    public function test_the_feed_stops_after_the_last_scenario(): void
    {
        $only = $this->makeRun('S01');
        $this->artisan('study:queue', ['--wave' => '1', '--by-scenario' => true])->assertSuccessful();
        $this->jobRow($only->id, availableIn: 3600);
        Queue::fake();

        $this->artisan('study:feed')->assertSuccessful();

        Queue::assertNothingPushed();
        $this->assertNull(app(ScenarioFeed::class)->state());
        $this->assertSame(1, StudyEvent::where('kind', 'feed_done')->count());
    }

    public function test_the_feed_does_nothing_while_paused(): void
    {
        $this->startedWithTwoScenarios();
        app(PauseFlag::class)->pause('Key revoked', 'auth', PauseSource::Breaker);

        $this->artisan('study:feed')->assertSuccessful();

        $this->assertSame('S01', app(ScenarioFeed::class)->state()['scenario']);
        $this->assertSame(0, StudyEvent::count());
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

    /** @param array{0: string, 1: list<int>} $next */
    private function scenariosYielding(array $next): OpenScenarios
    {
        return new class(app(SpokenTurns::class), app(GiveUp::class), $next) extends OpenScenarios
        {
            public function __construct(SpokenTurns $spoken, GiveUp $giveUp, private readonly array $answer)
            {
                parent::__construct($spoken, $giveUp);
            }

            public function next(StudyWave $wave, ?string $after = null): ?array
            {
                return $this->answer;
            }

            public function openUpTo(StudyWave $wave, string $scenario): array
            {
                return [];
            }

            public function runs(StudyWave $wave, string $scenario): array
            {
                return [];
            }
        };
    }

    /** @return array{0: Project, 1: Project, 2: Project} two runs of S01 (started), one of S02 */
    private function startedWithTwoScenarios(): array
    {
        $a = $this->makeRun('S01');
        $b = $this->makeRun('S01');
        $next = $this->makeRun('S02');
        $this->artisan('study:queue', ['--wave' => '1', '--by-scenario' => true])->assertSuccessful();

        return [$a, $b, $next];
    }

    private function makeRun(string $scenario, int $spoken = 0, string $wave = '1'): Project
    {
        $project = Project::factory()->create(['turn_budget' => 2]);

        foreach (['study' => 'T', 'wave' => $wave, 'scenario' => $scenario] as $category => $name) {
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

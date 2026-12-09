<?php

namespace Tests\Feature\Study\Control;

use App\Discussion\Metrics\SpokenTurns;
use App\Jobs\RunStudyProject;
use App\Models\Project;
use App\Models\StudyWave;
use App\Services\Study\Control\ContinueReport;
use App\Services\Study\Control\ContinueRuns;
use App\Services\Study\Control\ControlRefused;
use App\Services\Study\Control\GiveUp;
use App\Services\Study\Control\OpenScenarios;
use App\Services\Study\Control\QueueRuns;
use App\Services\Study\Control\ReplaceRun;
use App\Services\Study\Control\ScenarioFeed;
use App\Services\Study\Control\StartFeed;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Study\BuildsStudyCells;
use Tests\Feature\Study\UsesTemporaryPauseFile;
use Tests\TestCase;

/** The services behind both the study:* commands and the dashboard buttons. */
class ControlServicesTest extends TestCase
{
    use BuildsStudyCells;
    use RefreshDatabase;
    use UsesTemporaryPauseFile;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
    }

    public function test_queue_runs_counts_queued_finished_superseded_and_unbudgeted(): void
    {
        $open = $this->cell();
        $finished = $this->cell(spoken: 2);
        $superseded = $this->cell();
        app(GiveUp::class)->mark($superseded);
        $unbudgeted = Project::factory()->create(['turn_budget' => null]);

        $report = app(QueueRuns::class)->queue(collect([$open, $finished, $superseded, $unbudgeted]));

        $this->assertSame([1, 0, 1, 1, [$unbudgeted->id]], [$report->queued, $report->alreadyQueued, $report->finished, $report->superseded, $report->unbudgeted]);
        Queue::assertPushed(RunStudyProject::class, 1);
    }

    public function test_a_seed_still_queues_every_open_run_once(): void
    {
        $projects = collect(range(1, 6))->map(fn () => $this->cell());

        app(QueueRuns::class)->queue($projects, 'seed');
        $pushed = Queue::pushed(RunStudyProject::class)->map->projectId->all();

        $this->assertCount(6, $pushed);
        $this->assertEqualsCanonicalizing($projects->pluck('id')->all(), $pushed);
    }

    public function test_start_feed_refuses_an_active_feed_only_when_not_replacing(): void
    {
        $wave = $this->wave();
        $run = $this->scenarioRun('S01');
        app(ScenarioFeed::class)->start($wave->id, 'S01', null);

        try {
            app(StartFeed::class)->start($wave, replace: false);
            $this->fail('Expected a refusal.');
        } catch (ControlRefused $e) {
            $this->assertSame('feed_active', $e->reason);
        }
        Queue::assertNothingPushed();

        $start = app(StartFeed::class)->start($wave);

        $this->assertSame('S01', $start->scenario);
        $this->assertSame(1, $start->report->queued);
        $this->assertSame([$run->id], Queue::pushed(RunStudyProject::class)->map->projectId->all());
    }

    public function test_start_feed_refuses_an_unstartable_wave_only_on_the_dashboard_path(): void
    {
        $wave = $this->wave();
        $run = $this->scenarioRun('S01');
        $this->spokenTurn($run, 1);

        try {
            app(StartFeed::class)->start($wave, replace: false);
            $this->fail('Expected a refusal.');
        } catch (ControlRefused $e) {
            $this->assertSame('not_startable', $e->reason);
        }
        Queue::assertNothingPushed();

        $this->assertSame('S01', app(StartFeed::class)->start($wave)->scenario);
    }

    public function test_start_feed_refuses_an_unapplied_wave_from_the_dashboard(): void
    {
        $wave = $this->wave();
        $this->scenarioRun('S01');
        $wave->update(['applied_at' => null]);

        $this->expectException(ControlRefused::class);

        app(StartFeed::class)->start($wave, replace: false);
    }

    public function test_start_feed_refuses_unknown_run_ids_and_writes_no_feed(): void
    {
        $wave = $this->wave();
        $this->scenarioRun('S01');
        $this->app->instance(OpenScenarios::class, new class(app(SpokenTurns::class), app(GiveUp::class)) extends OpenScenarios
        {
            public function next(StudyWave $wave, ?string $after = null): ?array
            {
                return ['S01', [999999]];
            }
        });

        try {
            app(StartFeed::class)->start($wave);
            $this->fail('Expected a refusal.');
        } catch (ControlRefused $e) {
            $this->assertSame('unknown_runs', $e->reason);
        }
        $this->assertNull(app(ScenarioFeed::class)->state());
        Queue::assertNothingPushed();
    }

    public function test_start_feed_refuses_a_wave_without_open_runs(): void
    {
        $wave = $this->wave();

        $this->expectException(ControlRefused::class);
        $this->expectExceptionMessage('has no open runs');

        app(StartFeed::class)->start($wave);
    }

    public function test_startable_offers_only_applied_unstarted_waves_with_open_runs_of_the_newest_study(): void
    {
        $old = StudyWave::create(['study' => 'OLD', 'number' => 1, 'first_scenario' => 1, 'last_scenario' => 1,
            'manifest' => '{}', 'manifest_sha256' => str_repeat('a', 64), 'core_sha256' => str_repeat('b', 64), 'applied_at' => now()]);
        $wave = $this->wave();
        $this->scenarioRun('S01');

        $this->assertSame([$wave->id], app(StartFeed::class)->startable()->modelKeys());
        $this->assertNotContains($old->id, app(StartFeed::class)->startable()->modelKeys());
    }

    public function test_continue_runs_reports_each_outcome(): void
    {
        $given = $this->cell(spoken: 1);
        $finished = $this->cell(spoken: 2);
        $running = $this->cell();
        $unbudgeted = Project::factory()->create(['turn_budget' => null]);
        foreach ([$given, $finished, $unbudgeted] as $project) {
            app(GiveUp::class)->mark($project);
        }

        $report = app(ContinueRuns::class)->continue(collect([$given, $finished, $running, $unbudgeted]));

        $this->assertSame([
            $given->id => ContinueReport::CONTINUED,
            $finished->id => ContinueReport::FINISHED,
            $running->id => ContinueReport::NOT_GIVEN_UP,
            $unbudgeted->id => ContinueReport::NO_BUDGET,
        ], $report->outcomes);
        $this->assertSame([$given->id => 1], $report->turns);
        $this->assertFalse(app(GiveUp::class)->isMarked($given));
        $this->assertTrue(app(GiveUp::class)->isMarked($finished));
    }

    public function test_given_up_lists_only_unfinished_given_up_runs(): void
    {
        $waiting = $this->cell(spoken: 1);
        $finished = $this->cell(spoken: 2);
        $running = $this->cell();
        app(GiveUp::class)->mark($waiting);
        app(GiveUp::class)->mark($finished);

        $this->assertSame([['id' => $waiting->id, 'spoken' => 1, 'budget' => 2]], app(ContinueRuns::class)->givenUp()->all());
        $this->assertEqualsCanonicalizing([$waiting->id, $finished->id], app(GiveUp::class)->all());
        $this->assertNotContains($running->id, app(GiveUp::class)->all());
    }

    public function test_replace_run_refuses_a_run_that_is_not_given_up_with_a_reason(): void
    {
        $run = $this->cell();

        try {
            app(ReplaceRun::class)->replace($run);
            $this->fail('Expected a refusal.');
        } catch (ControlRefused $e) {
            $this->assertSame(['not_given_up', ['id' => $run->id]], [$e->reason, $e->params]);
        }
    }

    private function wave(): StudyWave
    {
        return StudyWave::create(['study' => 'T', 'number' => 1, 'first_scenario' => 1, 'last_scenario' => 2,
            'manifest' => '{}', 'manifest_sha256' => str_repeat('a', 64), 'core_sha256' => str_repeat('b', 64), 'applied_at' => now()]);
    }

    private function scenarioRun(string $scenario): Project
    {
        $project = Project::factory()->create(['turn_budget' => 2]);

        foreach (['study' => 'T', 'wave' => '1', 'scenario' => $scenario] as $category => $name) {
            $value = $this->value(config("study.tags.{$category}"), $name);
            $project->setTag($this->categories[config("study.tags.{$category}")], $value);
        }

        return $project;
    }
}

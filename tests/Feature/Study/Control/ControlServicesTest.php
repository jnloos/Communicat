<?php

namespace Tests\Feature\Study\Control;

use App\Jobs\RunStudyProject;
use App\Models\Project;
use App\Services\Study\Control\ContinueReport;
use App\Services\Study\Control\ContinueRuns;
use App\Services\Study\Control\ControlRefused;
use App\Services\Study\Control\GiveUp;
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

    public function test_start_feed_refuses_an_active_feed_on_every_path(): void
    {
        $run = $this->scenarioRun('S01');
        app(ScenarioFeed::class)->start('T', 'S01', null);

        try {
            app(StartFeed::class)->start();
            $this->fail('Expected a refusal.');
        } catch (ControlRefused $e) {
            $this->assertSame('feed_active', $e->reason);
        }
        Queue::assertNothingPushed();

        app(ScenarioFeed::class)->stop();
        $start = app(StartFeed::class)->start();

        $this->assertSame(['T', 'S01'], [$start->study, $start->scenario]);
        $this->assertSame(1, $start->report->queued);
        $this->assertSame([$run->id], Queue::pushed(RunStudyProject::class)->map->projectId->all());
    }

    public function test_a_started_study_with_open_runs_can_be_started_again(): void
    {
        $run = $this->scenarioRun('S01');
        $this->spokenTurn($run, 1);

        $this->assertSame('S01', app(StartFeed::class)->start()->scenario);
    }

    public function test_start_feed_refuses_a_study_without_open_runs(): void
    {
        $this->expectException(ControlRefused::class);
        $this->expectExceptionMessage('has no open runs');

        app(StartFeed::class)->start('T');
    }

    public function test_start_feed_takes_the_newest_study(): void
    {
        $this->scenarioRun('S01', 'OLD');
        $run = $this->scenarioRun('S01');

        $this->assertSame('T', app(StartFeed::class)->start()->study);
        $this->assertSame([$run->id], Queue::pushed(RunStudyProject::class)->map->projectId->all());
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
        $this->assertSame([$given->id], $report->ids(ContinueReport::CONTINUED));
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
        $this->assertEqualsCanonicalizing([$waiting->id, $finished->id], app(GiveUp::class)->marked());
        $this->assertNotContains($running->id, app(GiveUp::class)->marked());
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

    private function scenarioRun(string $scenario, string $study = 'T'): Project
    {
        $project = Project::factory()->create(['turn_budget' => 2]);

        foreach (['study' => $study, 'scenario' => $scenario] as $category => $name) {
            $value = $this->value(config("study.tags.{$category}"), $name);
            $project->setTag($this->categories[config("study.tags.{$category}")], $value);
        }

        return $project;
    }
}

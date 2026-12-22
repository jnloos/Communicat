<?php

namespace Tests\Feature\Study;

use App\Jobs\RunStudyProject;
use App\Livewire\Study\MainStudyDashboard;
use App\Livewire\Study\ProgressPage;
use App\Models\Project;
use App\Models\StudyEvent;
use App\Models\StudyRun;
use App\Models\User;
use App\Services\Study\Control\BatchFeed;
use App\Services\Study\Control\GiveUp;
use App\Services\Study\Control\PauseFlag;
use App\Services\Study\Planning\PlanWriter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\Feature\Study\Planning\PlanWriterTest;
use Tests\TestCase;

/** The dashboard's console controls: start study, stop feed, continue, replace. The commands' own tests pin the shared services. */
class ProgressPageRunControlsTest extends TestCase
{
    use BuildsStudyCells;
    use RefreshDatabase;
    use RegistersFixtureStudy;
    use UsesTemporaryPauseFile;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        $this->actingAs(User::factory()->create(['is_admin' => true]));
    }

    public function test_start_study_parks_the_action_and_only_confirming_queues_the_first_batch(): void
    {
        $first = [$this->makeRun('S01'), $this->makeRun('S01')];
        $this->makeRun('S02');
        $page = Livewire::test(MainStudyDashboard::class)->call('askToStart');

        $page->assertSet('pendingMethod', 'startFeed')->assertSet('pendingParams', []);
        $page->assertDispatched('open-confirm', fn ($name, $params) => $params['variant'] === 'primary');
        $this->assertStringContainsString('study main', $page->get('confirmMessage'));
        $this->assertStringContainsString('2 runs', $page->get('confirmMessage'));
        Queue::assertNothingPushed();
        $this->assertNull(app(BatchFeed::class)->state());

        $page->call('executeConfirmed');

        $this->assertEqualsCanonicalizing(array_map(fn (Project $p) => $p->id, $first), $this->pushedIds());
        $this->assertSame('S01', app(BatchFeed::class)->state()['batch']);
        $page->assertSet('noticeVariant', 'success');
        $this->assertStringContainsString('2 runs queued, 0 were already in the queue', $page->get('notice'));
        $this->assertSame(1, StudyEvent::where('kind', 'manual')->count());
        $this->assertSame(1, StudyEvent::where('message', 'like', 'Feed on study main started by%')->count());
    }

    public function test_the_study_halts_after_each_scenario_until_the_next_start(): void
    {
        $first = $this->makeRun('S01');
        $second = $this->makeRun('S02');
        $page = Livewire::test(MainStudyDashboard::class)->call('askToStart');
        $this->assertStringContainsString('After batch S01 the study halts', $page->get('confirmMessage'));
        $page->call('executeConfirmed');
        $this->spokenTurn($first, 1);
        $this->spokenTurn($first, 2);

        $this->artisan('study:feed')->assertSuccessful();

        $this->assertNull(app(BatchFeed::class)->state());
        $this->assertSame([$first->id], $this->pushedIds(), 'the tick queues no second scenario');
        $this->travel(1)->hours();
        $page = Livewire::test(MainStudyDashboard::class)->assertSee(__('study.progress.halted_heading'))
            ->assertDontSee(__('study.progress.stale_heading'));

        $page->call('askToStart')->call('executeConfirmed');

        $this->assertSame([$first->id, $second->id], $this->pushedIds());
        $this->assertSame(['S02'], app(BatchFeed::class)->state()['batches']);
    }

    public function test_a_parked_straggler_does_not_block_the_next_scenario(): void
    {
        $straggler = $this->makeRun('S01');
        $this->spokenTurn($straggler, 1);
        $this->jobRow($straggler->id);
        DB::table('jobs')->update(['available_at' => now()->addHour()->timestamp]);
        $next = $this->makeRun('S02');

        Livewire::test(MainStudyDashboard::class)->call('askToStart')->call('executeConfirmed');

        $this->assertSame([$next->id], $this->pushedIds());
        $this->assertSame(['S02'], app(BatchFeed::class)->state()['batches']);
    }

    public function test_the_study_dropdown_lists_the_registered_studies_and_defaults_to_the_newest_planned(): void
    {
        $this->makeRun('S01', 'mini');
        $this->makeRun('S01', 'main');

        $page = Livewire::test(ProgressPage::class)->assertSee('data-start-study', false)->assertSet('study', 'main');
        $page->assertSeeInOrder(['>main<', '>mini<'], false);

        $this->makeRun('S01', 'mini');

        Livewire::test(ProgressPage::class)->assertSet('study', 'mini');
        Livewire::test(MainStudyDashboard::class)->assertSet('study', 'mini');
    }

    public function test_the_chosen_study_is_the_one_that_starts(): void
    {
        $main = $this->makeRun('S01', 'main');
        $mini = $this->makeRun('S01', 'mini');

        $shell = Livewire::test(ProgressPage::class)->set('study', 'mini')->assertSet('study', 'mini');
        $page = Livewire::test(MainStudyDashboard::class, ['study' => $shell->get('study')])->call('askToStart');

        $this->assertStringContainsString('study mini', $page->get('confirmMessage'));
        $page->call('executeConfirmed');

        $this->assertSame([$mini->id], $this->pushedIds());
        $this->assertSame('mini', app(BatchFeed::class)->state()['study']);
        $this->assertNotContains($main->id, $this->pushedIds());
    }

    public function test_start_study_reports_runs_that_were_already_queued(): void
    {
        $a = $this->makeRun('S01');
        $this->makeRun('S01');
        $this->jobRow($a->id);

        $page = Livewire::test(MainStudyDashboard::class)->call('askToStart')->call('executeConfirmed');

        $this->assertStringContainsString('1 runs queued, 1 were already in the queue', $page->get('notice'));
        $this->assertCount(1, $this->pushedIds());
    }

    public function test_start_study_refuses_while_a_feed_is_active(): void
    {
        $this->makeRun('S01');
        app(BatchFeed::class)->start('main', 'S01');

        $page = Livewire::test(MainStudyDashboard::class)->call('askToStart')->call('executeConfirmed');

        $page->assertSet('noticeVariant', 'warning');
        $this->assertStringContainsString('already active', $page->get('notice'));
        Queue::assertNothingPushed();
    }

    public function test_a_stale_start_without_open_runs_is_refused_on_the_server(): void
    {
        $run = $this->makeRun('S01');
        $this->spokenTurn($run, 1);
        $this->spokenTurn($run, 2);

        $page = Livewire::test(MainStudyDashboard::class)->call('startFeed');

        $page->assertSet('noticeVariant', 'warning');
        $this->assertStringContainsString('no open runs', $page->get('notice'));
        Queue::assertNothingPushed();
        $this->assertNull(app(BatchFeed::class)->state());
    }

    public function test_continue_while_paused_says_so(): void
    {
        $run = $this->givenUp(spoken: 1);
        app(PauseFlag::class)->pause();

        $page = Livewire::test(MainStudyDashboard::class)->call('continueRun', $run->id);

        $this->assertStringContainsString('paused', $page->get('notice'));
    }

    public function test_a_study_without_open_runs_is_not_offered_and_not_confirmable(): void
    {
        Livewire::test(MainStudyDashboard::class)->assertSee(__('study.control.no_startable'))
            ->call('askToStart')->assertSet('pendingMethod', null)
            ->assertSee(__('study.control.notice.not_startable'));
    }

    public function test_a_study_with_open_runs_is_offered_even_once_started(): void
    {
        $started = $this->makeRun('S01');
        $this->spokenTurn($started, 1);

        Livewire::test(MainStudyDashboard::class)->assertSee('data-start-feed', false);
    }

    public function test_starting_while_paused_says_so(): void
    {
        $this->makeRun('S01');
        app(PauseFlag::class)->pause();

        $page = Livewire::test(MainStudyDashboard::class)->call('askToStart')->call('executeConfirmed');

        $this->assertStringContainsString('paused', $page->get('notice'));
    }

    public function test_a_non_admin_cannot_start_the_study_even_through_the_confirmation(): void
    {
        $this->makeRun('S01');
        $page = Livewire::test(MainStudyDashboard::class)->call('askToStart');
        $this->actingAs(User::factory()->create());

        $page->call('executeConfirmed')->assertForbidden();

        Queue::assertNothingPushed();
        $this->assertNull(app(BatchFeed::class)->state());
    }

    public function test_the_page_shows_the_feed_status(): void
    {
        Livewire::test(MainStudyDashboard::class)->assertSee(__('study.control.feed_none'))->assertDontSee('data-stop-feed', false);

        app(BatchFeed::class)->start('main', 'S02', true);

        Livewire::test(MainStudyDashboard::class)->assertSee('data-stop-feed', false)->assertSee('batch S02')->assertSee(__('study.control.order_shuffled'));
    }

    public function test_stop_feed_asks_first_and_then_ends_it(): void
    {
        app(BatchFeed::class)->start('main', 'S01');
        $page = Livewire::test(MainStudyDashboard::class)->call('askToStopFeed');

        $page->assertSet('pendingMethod', 'stopFeed')->assertDispatched('open-confirm');
        $this->assertNotNull(app(BatchFeed::class)->state());

        $page->call('executeConfirmed');

        $this->assertNull(app(BatchFeed::class)->state());
        $this->assertSame(__('study.control.notice.feed_stopped'), $page->get('notice'));
        $this->assertSame(1, StudyEvent::where('kind', 'manual')->count());
    }

    public function test_stop_feed_without_a_feed_says_so(): void
    {
        $page = Livewire::test(MainStudyDashboard::class)->call('askToStopFeed')->call('executeConfirmed');

        $page->assertSet('noticeVariant', 'warning');
        $this->assertSame(__('study.control.notice.no_feed'), $page->get('notice'));
        $this->assertSame(0, StudyEvent::count());
    }

    public function test_a_non_admin_cannot_stop_the_feed(): void
    {
        app(BatchFeed::class)->start('main', 'S01');
        $page = Livewire::test(MainStudyDashboard::class)->call('askToStopFeed');
        $this->actingAs(User::factory()->create());

        $page->call('executeConfirmed')->assertForbidden();

        $this->assertNotNull(app(BatchFeed::class)->state());
    }

    public function test_continue_asks_first_and_then_unmarks_and_queues_the_run(): void
    {
        $run = $this->givenUp();
        $page = Livewire::test(MainStudyDashboard::class)->assertSee("data-given-up-run=\"{$run->id}\"", false)->call('askToContinue', $run->id);

        $page->assertSet('pendingMethod', 'continueRun')->assertSet('pendingParams', [$run->id]);
        $this->assertTrue(app(GiveUp::class)->isMarked($run));

        $page->call('executeConfirmed');

        $this->assertFalse(app(GiveUp::class)->isMarked($run));
        $this->assertSame([$run->id], $this->pushedIds());
        $this->assertSame("Run {$run->id} continued.", $page->get('notice'));
        $this->assertSame(1, StudyEvent::where('kind', 'run_continued')->where('project_id', $run->id)->count());
    }

    public function test_a_second_continue_of_the_same_run_finds_it_not_given_up_any_more(): void
    {
        $run = $this->givenUp();
        $page = Livewire::test(MainStudyDashboard::class)->call('askToContinue', $run->id)->call('executeConfirmed');
        $page->call('askToContinue', $run->id)->call('executeConfirmed');

        $page->assertSet('noticeVariant', 'warning');
        $this->assertStringContainsString("Run {$run->id} is not given up", $page->get('notice'));
        $this->assertCount(1, $this->pushedIds());
        $this->assertSame(1, StudyEvent::where('kind', 'run_continued')->count());
    }

    public function test_continue_all_continues_every_given_up_run_that_is_not_finished(): void
    {
        $a = $this->givenUp();
        $b = $this->givenUp();
        $finished = $this->givenUp(spoken: 2);
        $page = Livewire::test(MainStudyDashboard::class)->call('askToContinueAll');

        $page->assertSet('pendingMethod', 'continueAll');
        $this->assertStringContainsString('all 2 given-up runs', $page->get('confirmMessage'));

        $page->call('executeConfirmed');

        $this->assertEqualsCanonicalizing([$a->id, $b->id], $this->pushedIds());
        $this->assertTrue(app(GiveUp::class)->isMarked($finished));
        $this->assertStringContainsString('2 runs continued', $page->get('notice'));
    }

    public function test_continue_all_with_nothing_given_up_says_so(): void
    {
        $page = Livewire::test(MainStudyDashboard::class)->call('askToContinueAll')->call('executeConfirmed');

        $this->assertSame(__('study.control.notice.nothing_given_up'), $page->get('notice'));
        Queue::assertNothingPushed();
    }

    public function test_a_non_admin_cannot_continue_a_run(): void
    {
        $run = $this->givenUp();
        $page = Livewire::test(MainStudyDashboard::class)->call('askToContinue', $run->id);
        $this->actingAs(User::factory()->create());

        $page->call('executeConfirmed')->assertForbidden();

        $this->assertTrue(app(GiveUp::class)->isMarked($run));
    }

    public function test_replace_asks_first_and_then_writes_and_queues_the_replacement(): void
    {
        [$original, $plan] = $this->plannedRun();
        app(GiveUp::class)->mark($original);
        $projects = Project::count();
        $page = Livewire::test(MainStudyDashboard::class)->call('askToReplace', $original->id);

        $page->assertSet('pendingMethod', 'replaceRun')->assertSet('pendingParams', [$original->id]);
        $this->assertSame($projects, Project::count());

        $page->call('executeConfirmed');

        $new = Project::findOrFail(StudyRun::where('uuid', $plan->withAttempt(2)->uuid)->value('project_id'));
        $this->assertSame($projects + 1, Project::count());
        $this->assertSame([$new->id], $this->pushedIds());
        $this->assertStringContainsString("Replacement :a2 of run {$original->id} created and queued as project {$new->id}", $page->get('notice'));
        $this->assertSame(1, StudyEvent::where('kind', 'run_replaced')->count());
    }

    public function test_replace_of_a_run_that_is_not_given_up_does_nothing_and_says_why(): void
    {
        [$original] = $this->plannedRun();
        $projects = Project::count();

        $page = Livewire::test(MainStudyDashboard::class)->call('askToReplace', $original->id)->call('executeConfirmed');

        $page->assertSet('noticeVariant', 'warning');
        $this->assertStringContainsString("Run {$original->id} is not given up", $page->get('notice'));
        $this->assertSame($projects, Project::count());
        Queue::assertNothingPushed();
    }

    public function test_a_second_replace_while_the_first_still_runs_is_refused(): void
    {
        [$original] = $this->plannedRun();
        app(GiveUp::class)->mark($original);
        $page = Livewire::test(MainStudyDashboard::class)->call('askToReplace', $original->id)->call('executeConfirmed');
        $projects = Project::count();

        $page->call('askToReplace', $original->id)->call('executeConfirmed');

        $this->assertStringContainsString('still runs', $page->get('notice'));
        $this->assertSame($projects, Project::count());
    }

    public function test_a_non_admin_cannot_replace_a_run(): void
    {
        [$original] = $this->plannedRun();
        app(GiveUp::class)->mark($original);
        $projects = Project::count();
        $page = Livewire::test(MainStudyDashboard::class)->call('askToReplace', $original->id);
        $this->actingAs(User::factory()->create());

        $page->call('executeConfirmed')->assertForbidden();

        $this->assertSame($projects, Project::count());
    }

    public function test_the_page_shows_no_share_or_profile_outcome_in_the_controls(): void
    {
        $run = $this->givenUp();

        Livewire::test(MainStudyDashboard::class)->assertSee("Run #{$run->id}: 0/2 turns")->assertDontSee('data-share', false);
    }

    /** A planned run of a real study (PlanWriterTest::tiny), for replace. @return array{0: Project, 1: \App\Services\Study\Studies\Main\MainRun} */
    private function plannedRun(): array
    {
        $study = PlanWriterTest::tiny();
        $this->registerStudy($study);
        $owner = User::factory()->create(['is_admin' => true]);
        app(PlanWriter::class)->write($study, PlansBatches::range($study, 1, 1), $owner);
        $plan = PlansBatches::range($study, 1, 1)[5];

        return [Project::findOrFail(StudyRun::where('uuid', $plan->uuid)->value('project_id')), $plan];
    }

    private function givenUp(int $spoken = 0): Project
    {
        $run = $this->cell(spoken: $spoken);
        app(GiveUp::class)->mark($run);

        return $run;
    }

    private function makeRun(string $batch, string $study = 'main'): Project
    {
        $project = Project::factory()->create(['turn_budget' => 2]);

        foreach (['study' => $study, 'batch' => $batch] as $category => $name) {
            $value = $this->value(config("study.tags.{$category}"), $name);
            $project->setTag($this->categories[config("study.tags.{$category}")], $value);
        }

        return $project;
    }

    /** @return list<int> */
    private function pushedIds(): array
    {
        return Queue::pushed(RunStudyProject::class)->map(fn (RunStudyProject $job) => $job->projectId)->values()->all();
    }

    /** What the database queue writes, which Queue::fake() does not. */
    private function jobRow(int $projectId): void
    {
        DB::table('jobs')->insert([
            'queue' => 'study', 'attempts' => 0, 'reserved_at' => null,
            'available_at' => now()->timestamp, 'created_at' => now()->timestamp,
            'payload' => '{"data":{"command":"O:28:\"App\\\\Jobs\\\\RunStudyProject\":1:{s:9:\"projectId\";i:'.$projectId.';}"}}',
        ]);
    }
}

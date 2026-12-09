<?php

namespace Tests\Feature\Study;

use App\Console\Commands\Study\VerifyStudy;
use App\Jobs\RunStudyProject;
use App\Livewire\Study\ProgressPage;
use App\Models\Project;
use App\Models\StudyEvent;
use App\Models\StudyWave;
use App\Models\User;
use App\Services\Study\Control\GiveUp;
use App\Services\Study\Control\PauseFlag;
use App\Services\Study\Control\PauseSource;
use App\Services\Study\Control\ScenarioFeed;
use App\Services\Study\Planning\Planner;
use App\Services\Study\Planning\WaveWriter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\Feature\Study\Planning\WaveWriterTest;
use Tests\TestCase;

/** The dashboard's console controls: start wave, stop feed, continue, replace. The commands' own tests pin the shared services. */
class ProgressPageRunControlsTest extends TestCase
{
    use BuildsStudyCells;
    use RefreshDatabase;
    use UsesTemporaryPauseFile;

    private StudyWave $wave;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        $this->wave = StudyWave::create([
            'study' => 'T', 'number' => 1, 'first_scenario' => 1, 'last_scenario' => 2,
            'manifest' => '{}', 'manifest_sha256' => str_repeat('a', 64), 'core_sha256' => str_repeat('b', 64), 'applied_at' => now(),
        ]);
    }

    // --- Start wave ---

    public function test_start_wave_parks_the_action_and_only_confirming_queues_the_first_scenario(): void
    {
        $first = [$this->makeRun('S01'), $this->makeRun('S01')];
        $this->makeRun('S02');
        $page = Livewire::test(ProgressPage::class)->set('waveToStart', 1)->call('askToStartWave');

        $page->assertSet('pendingMethod', 'startWave')->assertSet('pendingParams', [1]);
        $page->assertDispatched('open-confirm', fn ($name, $params) => $params['variant'] === 'primary');
        $this->assertStringContainsString('wave 1', $page->get('confirmMessage'));
        $this->assertStringContainsString('2 runs', $page->get('confirmMessage'));
        Queue::assertNothingPushed();
        $this->assertNull(app(ScenarioFeed::class)->state());

        $page->call('executeConfirmed');

        $this->assertEqualsCanonicalizing(array_map(fn (Project $p) => $p->id, $first), $this->pushedIds());
        $this->assertSame('S01', app(ScenarioFeed::class)->state()['scenario']);
        $page->assertSet('noticeVariant', 'success');
        $this->assertStringContainsString('2 runs queued, 0 were already in the queue', $page->get('notice'));
        $this->assertSame(1, StudyEvent::where('kind', 'manual')->count());
        $this->assertLockReleased('feed');
    }

    public function test_start_wave_reports_runs_that_were_already_queued(): void
    {
        $a = $this->makeRun('S01');
        $this->makeRun('S01');
        $this->jobRow($a->id);

        $page = Livewire::test(ProgressPage::class)->set('waveToStart', 1)->call('askToStartWave')->call('executeConfirmed');

        $this->assertStringContainsString('1 runs queued, 1 were already in the queue', $page->get('notice'));
        $this->assertCount(1, $this->pushedIds());
    }

    public function test_start_wave_refuses_while_a_feed_is_active(): void
    {
        $this->makeRun('S01');
        app(ScenarioFeed::class)->start($this->wave->id, 'S01', null);

        $page = Livewire::test(ProgressPage::class)->set('waveToStart', 1)->call('askToStartWave')->call('executeConfirmed');

        $page->assertSet('noticeVariant', 'warning');
        $this->assertStringContainsString('already active', $page->get('notice'));
        Queue::assertNothingPushed();
    }

    public function test_a_stale_start_of_a_started_wave_is_refused_on_the_server(): void
    {
        $started = $this->makeRun('S01');
        $this->spokenTurn($started, 1);

        $page = Livewire::test(ProgressPage::class)->call('startWave', 1);

        $page->assertSet('noticeVariant', 'warning');
        $this->assertStringContainsString('not startable', $page->get('notice'));
        Queue::assertNothingPushed();
        $this->assertNull(app(ScenarioFeed::class)->state());
    }

    public function test_start_and_stop_share_one_lock_and_continue_and_replace_share_another(): void
    {
        $this->makeRun('S01');
        $held = Cache::lock('study-ui:feed', 60);
        $held->get();
        $page = Livewire::test(ProgressPage::class)->call('stopFeed');
        $this->assertStringContainsString('already running', $page->get('notice'));
        $page->call('startWave', 1);
        $this->assertStringContainsString('already running', $page->get('notice'));
        $held->release();

        [$original] = $this->plannedRun();
        app(GiveUp::class)->mark($original);
        Cache::lock('study-ui:runs', 60)->get();
        $page->call('replaceRun', $original->id);
        $this->assertStringContainsString('already running', $page->get('notice'));
        $page->call('continueRun', $original->id);
        $this->assertStringContainsString('already running', $page->get('notice'));
    }

    public function test_continue_while_paused_says_so(): void
    {
        $run = $this->givenUp(spoken: 1);
        app(PauseFlag::class)->pause('lunch', 'manual', PauseSource::Manual);

        $page = Livewire::test(ProgressPage::class)->call('continueRun', $run->id);

        $this->assertStringContainsString('paused', $page->get('notice'));
    }

    public function test_the_control_data_is_cached_between_polls_and_dropped_after_an_action(): void
    {
        $this->makeRun('S01');
        $page = Livewire::test(ProgressPage::class);
        $this->assertNotNull(Cache::get('study.ui.control'));

        $this->givenUp(spoken: 1);
        $page->call('$refresh');
        $this->assertCount(0, Cache::get('study.ui.control')['givenUp']);

        $page->set('waveToStart', 1)->call('askToStartWave')->call('executeConfirmed');

        $this->assertCount(1, Cache::get('study.ui.control')['givenUp']);
    }

    public function test_the_second_of_two_clicks_is_blocked_by_the_lock(): void
    {
        $this->makeRun('S01');
        $page = Livewire::test(ProgressPage::class)->set('waveToStart', 1)->call('askToStartWave');
        $held = Cache::lock('study-ui:feed', 60);
        $this->assertTrue($held->get());

        $page->call('executeConfirmed');

        $page->assertSet('noticeVariant', 'warning');
        $this->assertStringContainsString('already running', $page->get('notice'));
        Queue::assertNothingPushed();
        $this->assertNull(app(ScenarioFeed::class)->state());
        $this->assertSame(0, StudyEvent::count());
    }

    public function test_a_wave_that_cannot_be_started_is_not_offered_and_not_confirmable(): void
    {
        $started = $this->makeRun('S01');
        $this->spokenTurn($started, 1);

        Livewire::test(ProgressPage::class)->assertSee(__('study.control.no_startable'))
            ->set('waveToStart', 1)->call('askToStartWave')->assertSet('pendingMethod', null)
            ->assertSee(__('study.control.notice.wave_not_startable'));

        $this->wave->forceFill(['applied_at' => null])->save();
        $this->makeRun('S02');

        Livewire::test(ProgressPage::class)->set('waveToStart', 1)->call('askToStartWave')->assertSet('pendingMethod', null);
    }

    public function test_an_applied_unstarted_wave_is_offered(): void
    {
        $this->makeRun('S01');

        Livewire::test(ProgressPage::class)->assertSee('data-start-wave', false);
    }

    public function test_a_hard_integrity_violation_warns_in_the_confirmation_but_does_not_block(): void
    {
        $this->makeRun('S01');
        Cache::forever(VerifyStudy::CACHE_KEY, ['at' => now()->timestamp, 'ok' => false, 'warnings' => [],
            'violations' => [['rule' => 'provenance', 'message' => 'Mixed commits.', 'runs' => [1]]]]);

        $page = Livewire::test(ProgressPage::class)->set('waveToStart', 1)->call('askToStartWave');

        $this->assertStringContainsString('provenance', $page->get('confirmMessage'));
        $page->assertSet('pendingMethod', 'startWave')->call('executeConfirmed');
        $this->assertCount(1, $this->pushedIds());
    }

    public function test_a_clean_integrity_result_adds_no_warning(): void
    {
        $this->makeRun('S01');
        Cache::forever(VerifyStudy::CACHE_KEY, ['at' => now()->timestamp, 'ok' => true, 'violations' => [], 'warnings' => []]);

        $page = Livewire::test(ProgressPage::class)->set('waveToStart', 1)->call('askToStartWave');

        $this->assertStringNotContainsString('integrity', $page->get('confirmMessage'));
    }

    public function test_starting_while_paused_says_so(): void
    {
        $this->makeRun('S01');
        app(PauseFlag::class)->pause('lunch', 'manual', PauseSource::Manual);

        $page = Livewire::test(ProgressPage::class)->set('waveToStart', 1)->call('askToStartWave')->call('executeConfirmed');

        $this->assertStringContainsString('paused', $page->get('notice'));
    }

    public function test_a_non_admin_cannot_start_a_wave_even_through_the_confirmation(): void
    {
        $this->makeRun('S01');
        $page = Livewire::test(ProgressPage::class)->set('waveToStart', 1)->call('askToStartWave');
        $this->actingAs(User::factory()->create());

        $page->call('executeConfirmed')->assertForbidden();

        Queue::assertNothingPushed();
        $this->assertNull(app(ScenarioFeed::class)->state());
    }

    // --- Feed status and stop ---

    public function test_the_page_shows_the_feed_status(): void
    {
        Livewire::test(ProgressPage::class)->assertSee(__('study.control.feed_none'))->assertDontSee('data-stop-feed', false);

        app(ScenarioFeed::class)->start($this->wave->id, 'S02', 'seed7');

        Livewire::test(ProgressPage::class)->assertSee('data-stop-feed', false)->assertSee('scenario S02')->assertSee('seed7');
    }

    public function test_stop_feed_asks_first_and_then_ends_it(): void
    {
        app(ScenarioFeed::class)->start($this->wave->id, 'S01', null);
        $page = Livewire::test(ProgressPage::class)->call('askToStopFeed');

        $page->assertSet('pendingMethod', 'stopFeed')->assertDispatched('open-confirm');
        $this->assertNotNull(app(ScenarioFeed::class)->state());

        $page->call('executeConfirmed');

        $this->assertNull(app(ScenarioFeed::class)->state());
        $this->assertSame(__('study.control.notice.feed_stopped'), $page->get('notice'));
        $this->assertSame(1, StudyEvent::where('kind', 'manual')->count());
        $this->assertLockReleased('feed');
    }

    public function test_stop_feed_without_a_feed_says_so(): void
    {
        $page = Livewire::test(ProgressPage::class)->call('askToStopFeed')->call('executeConfirmed');

        $page->assertSet('noticeVariant', 'warning');
        $this->assertSame(__('study.control.notice.no_feed'), $page->get('notice'));
        $this->assertSame(0, StudyEvent::count());
    }

    public function test_stop_feed_is_blocked_by_a_held_lock(): void
    {
        app(ScenarioFeed::class)->start($this->wave->id, 'S01', null);
        $page = Livewire::test(ProgressPage::class)->call('askToStopFeed');
        Cache::lock('study-ui:feed', 60)->get();

        $page->call('executeConfirmed');

        $this->assertSame(__('study.control.notice.busy'), $page->get('notice'));
        $this->assertNotNull(app(ScenarioFeed::class)->state());
    }

    public function test_a_non_admin_cannot_stop_the_feed(): void
    {
        app(ScenarioFeed::class)->start($this->wave->id, 'S01', null);
        $page = Livewire::test(ProgressPage::class)->call('askToStopFeed');
        $this->actingAs(User::factory()->create());

        $page->call('executeConfirmed')->assertForbidden();

        $this->assertNotNull(app(ScenarioFeed::class)->state());
    }

    // --- Continue ---

    public function test_continue_asks_first_and_then_unmarks_and_queues_the_run(): void
    {
        $run = $this->givenUp();
        $page = Livewire::test(ProgressPage::class)->assertSee("data-given-up-run=\"{$run->id}\"", false)->call('askToContinue', $run->id);

        $page->assertSet('pendingMethod', 'continueRun')->assertSet('pendingParams', [$run->id]);
        $this->assertTrue(app(GiveUp::class)->isMarked($run));

        $page->call('executeConfirmed');

        $this->assertFalse(app(GiveUp::class)->isMarked($run));
        $this->assertSame([$run->id], $this->pushedIds());
        $this->assertSame("Run {$run->id} continued.", $page->get('notice'));
        $this->assertSame(1, StudyEvent::where('kind', 'run_continued')->where('project_id', $run->id)->count());
        $this->assertLockReleased('runs');
    }

    public function test_a_second_continue_of_the_same_run_finds_it_not_given_up_any_more(): void
    {
        $run = $this->givenUp();
        $page = Livewire::test(ProgressPage::class)->call('askToContinue', $run->id)->call('executeConfirmed');
        $page->call('askToContinue', $run->id)->call('executeConfirmed');

        $page->assertSet('noticeVariant', 'warning');
        $this->assertStringContainsString("Run {$run->id} is not given up", $page->get('notice'));
        $this->assertCount(1, $this->pushedIds());
        $this->assertSame(1, StudyEvent::where('kind', 'run_continued')->count());
    }

    public function test_continue_is_blocked_by_a_held_lock(): void
    {
        $run = $this->givenUp();
        $page = Livewire::test(ProgressPage::class)->call('askToContinue', $run->id);
        Cache::lock('study-ui:runs', 60)->get();

        $page->call('executeConfirmed');

        $this->assertSame(__('study.control.notice.busy'), $page->get('notice'));
        $this->assertTrue(app(GiveUp::class)->isMarked($run));
        Queue::assertNothingPushed();
    }

    public function test_continue_all_continues_every_given_up_run_that_is_not_finished(): void
    {
        $a = $this->givenUp();
        $b = $this->givenUp();
        $finished = $this->givenUp(spoken: 2);
        $page = Livewire::test(ProgressPage::class)->call('askToContinueAll');

        $page->assertSet('pendingMethod', 'continueAll');
        $this->assertStringContainsString('all 2 given-up runs', $page->get('confirmMessage'));

        $page->call('executeConfirmed');

        $this->assertEqualsCanonicalizing([$a->id, $b->id], $this->pushedIds());
        $this->assertTrue(app(GiveUp::class)->isMarked($finished));
        $this->assertStringContainsString('2 runs continued', $page->get('notice'));
    }

    public function test_continue_all_with_nothing_given_up_says_so(): void
    {
        $page = Livewire::test(ProgressPage::class)->call('askToContinueAll')->call('executeConfirmed');

        $this->assertSame(__('study.control.notice.nothing_given_up'), $page->get('notice'));
        Queue::assertNothingPushed();
    }

    public function test_continue_all_is_blocked_by_a_held_lock(): void
    {
        $run = $this->givenUp();
        $page = Livewire::test(ProgressPage::class)->call('askToContinueAll');
        Cache::lock('study-ui:runs', 60)->get();

        $page->call('executeConfirmed');

        $this->assertSame(__('study.control.notice.busy'), $page->get('notice'));
        $this->assertTrue(app(GiveUp::class)->isMarked($run));
    }

    public function test_a_non_admin_cannot_continue_a_run(): void
    {
        $run = $this->givenUp();
        $page = Livewire::test(ProgressPage::class)->call('askToContinue', $run->id);
        $this->actingAs(User::factory()->create());

        $page->call('executeConfirmed')->assertForbidden();

        $this->assertTrue(app(GiveUp::class)->isMarked($run));
    }

    // --- Replace ---

    public function test_replace_asks_first_and_then_writes_and_queues_the_replacement(): void
    {
        [$original, $plan] = $this->plannedRun();
        app(GiveUp::class)->mark($original);
        $projects = Project::count();
        $page = Livewire::test(ProgressPage::class)->call('askToReplace', $original->id);

        $page->assertSet('pendingMethod', 'replaceRun')->assertSet('pendingParams', [$original->id]);
        $this->assertSame($projects, Project::count());

        $page->call('executeConfirmed');

        $new = Project::where('uuid', $plan->attempt(2)->uuid)->firstOrFail();
        $this->assertSame($projects + 1, Project::count());
        $this->assertSame([$new->id], $this->pushedIds());
        $this->assertStringContainsString("Replacement :a2 of run {$original->id} created and queued as project {$new->id}", $page->get('notice'));
        $this->assertSame(1, StudyEvent::where('kind', 'run_replaced')->count());
        $this->assertLockReleased('runs');
    }

    public function test_replace_of_a_run_that_is_not_given_up_does_nothing_and_says_why(): void
    {
        [$original] = $this->plannedRun();
        $projects = Project::count();

        $page = Livewire::test(ProgressPage::class)->call('askToReplace', $original->id)->call('executeConfirmed');

        $page->assertSet('noticeVariant', 'warning');
        $this->assertStringContainsString("Run {$original->id} is not given up", $page->get('notice'));
        $this->assertSame($projects, Project::count());
        Queue::assertNothingPushed();
    }

    public function test_replace_is_blocked_by_a_held_lock(): void
    {
        [$original] = $this->plannedRun();
        app(GiveUp::class)->mark($original);
        $projects = Project::count();
        $page = Livewire::test(ProgressPage::class)->call('askToReplace', $original->id);
        Cache::lock('study-ui:runs', 60)->get();

        $page->call('executeConfirmed');

        $this->assertSame(__('study.control.notice.busy'), $page->get('notice'));
        $this->assertSame($projects, Project::count());
    }

    public function test_a_second_replace_while_the_first_still_runs_is_refused(): void
    {
        [$original] = $this->plannedRun();
        app(GiveUp::class)->mark($original);
        $page = Livewire::test(ProgressPage::class)->call('askToReplace', $original->id)->call('executeConfirmed');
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
        $page = Livewire::test(ProgressPage::class)->call('askToReplace', $original->id);
        $this->actingAs(User::factory()->create());

        $page->call('executeConfirmed')->assertForbidden();

        $this->assertSame($projects, Project::count());
    }

    public function test_the_page_shows_no_share_or_profile_outcome_in_the_controls(): void
    {
        $run = $this->givenUp();

        Livewire::test(ProgressPage::class)->assertSee("Run #{$run->id} · 0/2 turns")->assertDontSee('data-share', false);
    }

    /** A planned run of a real wave (WaveWriterTest::tiny), for replace. @return array{0: Project, 1: \App\Services\Study\Planning\RunPlan} */
    private function plannedRun(): array
    {
        $manifest = WaveWriterTest::tiny();
        $owner = User::factory()->create(['is_admin' => true]);
        app(WaveWriter::class)->write(StudyWave::record($manifest, 1, 1, 1, $owner->id), $owner);
        $plan = (new Planner)->plan($manifest, 1, 1)[5];

        return [Project::where('uuid', $plan->uuid)->firstOrFail(), $plan];
    }

    private function givenUp(int $spoken = 0): Project
    {
        $run = $this->cell(spoken: $spoken);
        app(GiveUp::class)->mark($run);

        return $run;
    }

    private function makeRun(string $scenario): Project
    {
        $project = Project::factory()->create(['turn_budget' => 2]);

        foreach (['study' => 'T', 'wave' => '1', 'scenario' => $scenario] as $category => $name) {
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

    /** "Released after": a later action of the same key may take the lock again. */
    private function assertLockReleased(string $key): void
    {
        $lock = Cache::lock("study-ui:{$key}", 5);
        $this->assertTrue($lock->get(), "study-ui:{$key} is still held.");
        $lock->release();
    }
}

<?php

namespace Tests\Feature\Study\Dummy;

use App\Jobs\RunStudyProject;
use App\Livewire\Study\StandardDashboard;
use App\Models\Expert;
use App\Models\JobLog;
use App\Models\Project;
use App\Models\StudyEvent;
use App\Models\TagCategory;
use App\Models\TagScope;
use App\Models\User;
use App\Services\Study\Control\BatchFeed;
use App\Services\Study\Control\GiveUp;
use App\Services\Study\Control\ReplaceRun;
use App\Services\Study\Planning\StudyPlanning;
use App\Services\Study\Studies\Studies;
use App\Services\Study\Verify\IntegrityCheck;
use App\Services\StudyExport\StudyExport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\Feature\Study\UsesTemporaryPauseFile;
use Tests\TestCase;
use ZipArchive;

/**
 * A study of another design (DummyStudy: five agents, two batches, no focus, duo, block or scenario) plans, queues,
 * shows, verifies, replaces and exports through the generic services, without any code outside tests/ knowing it.
 */
class DummyStudyTest extends TestCase
{
    use RefreshDatabase;
    use UsesTemporaryPauseFile;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        config(['study.studies' => [DummyStudy::class]]);
        Queue::fake();
        $this->admin = User::factory()->create(['is_admin' => true]);
        $this->actingAs($this->admin);
    }

    public function test_the_registry_knows_only_the_dummy_study(): void
    {
        $this->assertSame(['dummy'], Studies::names());
        $this->assertInstanceOf(DummyStudy::class, Studies::find('dummy'));
        $this->assertSame(['A', 'B'], Studies::find('dummy')->batches());
    }

    public function test_it_plans_by_batch_and_writes_the_tags_its_runs_declare(): void
    {
        $this->artisan('study:plan', ['study' => 'dummy', '--batches' => 'all', '--dry-run' => true])
            ->expectsOutputToContain('Runs')
            ->assertSuccessful();
        $this->assertSame(0, Project::count());

        $this->artisan('study:plan', ['study' => 'dummy', '--batches' => 'C', '--dry-run' => true])->assertFailed();

        $this->artisan('study:plan', ['study' => 'dummy', '--batches' => 'all', '--apply' => true])
            ->expectsOutputToContain('Batch A written')
            ->expectsOutputToContain('Batch B written')
            ->assertSuccessful();

        $this->assertSame(4, Project::count());
        $this->assertSame(20, Expert::count());
        $this->assertSame([5, 5, 5, 5], Project::all()->map(fn (Project $run) => $run->experts->count())->all());
        $projectTags = TagCategory::ofScope(TagScope::Project)->with('values')->get()->mapWithKeys(fn (TagCategory $c) => [$c->name => $c->values->pluck('name')->sort()->values()->all()]);
        $this->assertSame(['A', 'B'], $projectTags['scenario']);
        $this->assertSame(['x', 'y'], $projectTags['arm']);
        $this->assertSame(['OrchestratorPipeline', 'ScorePipeline'], $projectTags['pipeline']);
        $this->assertSame(['dummy'], $projectTags['study']);
        $this->assertSame([], $projectTags->keys()->intersect(['focus profile', 'duo profile', 'block', 'focus seat'])->all());

        $this->artisan('study:plan', ['study' => 'dummy', '--batches' => 'all', '--apply' => true])->assertSuccessful();
        $this->assertSame(4, Project::count());
        $this->assertSame(20, Expert::count());
    }

    public function test_it_is_queued_and_fed_batch_by_batch(): void
    {
        $runs = $this->plan();

        $this->artisan('study:queue', ['study' => 'dummy'])->assertSuccessful();

        $this->assertEqualsCanonicalizing($this->idsOf($runs, 'A'), $this->pushedIds());
        $this->assertSame('A', app(BatchFeed::class)->state()['batch']);
        $this->artisan('study:queue', ['study' => 'dummy', '--batches' => 'B'])->assertFailed();

        $this->finish($this->idsOf($runs, 'A'));
        Queue::fake();
        $this->artisan('study:feed')->assertSuccessful();

        $this->assertEqualsCanonicalizing($this->idsOf($runs, 'B'), $this->pushedIds());
        $this->assertSame('B', app(BatchFeed::class)->state()['batch']);

        $this->finish($this->idsOf($runs, 'B'));
        $this->artisan('study:feed')->assertSuccessful();

        $this->assertNull(app(BatchFeed::class)->state());
        $this->assertSame(1, StudyEvent::where('kind', 'feed_done')->count());
    }

    public function test_a_chosen_batch_and_a_single_run_can_be_queued_too(): void
    {
        $runs = $this->plan();

        $this->artisan('study:queue', ['study' => 'dummy', '--batches' => 'B'])->assertSuccessful();
        $this->assertEqualsCanonicalizing($this->idsOf($runs, 'B'), $this->pushedIds());
        $this->assertSame('B', app(BatchFeed::class)->state()['batch']);

        app(BatchFeed::class)->stop();
        Queue::fake();
        $this->artisan('study:queue', ['--project' => [$runs[0]->id]])->assertSuccessful();

        $this->assertSame([$runs[0]->id], $this->pushedIds());
    }

    public function test_the_standard_dashboard_shows_the_batches_and_starts_the_study(): void
    {
        $runs = $this->plan();
        $this->finish([$runs[0]->id]);

        $this->get('/study')
            ->assertOk()
            ->assertSee(__('study.progress.heading'))
            ->assertSeeHtml('data-dashboard="standard"')
            ->assertSeeHtml('data-batch="A"')
            ->assertSeeHtml('data-batch="B"')
            ->assertDontSeeHtml('data-grid');
        $this->get('/study?study=dummy')->assertOk()->assertSeeHtml('data-batch="A"');

        $page = Livewire::test(StandardDashboard::class, ['study' => 'dummy'])->call('askToStart');
        $page->assertSet('pendingMethod', 'startFeed');
        $this->assertStringContainsString('batch A', $page->get('confirmMessage'));
        $this->assertStringContainsString('1 runs', $page->get('confirmMessage'));

        $batches = $page->viewData('report')['batches'];
        $this->assertSame(['A', 'B'], array_keys($batches));
        $this->assertSame(['total' => 2, 'done' => 1, 'started' => 0, 'open' => 1, 'given_up' => 0], $batches['A']);

        $page->call('executeConfirmed');
        $this->assertSame('A', app(BatchFeed::class)->state()['batch']);
    }

    public function test_only_admins_see_the_page(): void
    {
        $this->actingAs(User::factory()->create())->get('/study')->assertForbidden();
    }

    public function test_verify_judges_the_provenance_per_batch(): void
    {
        $runs = $this->plan();
        foreach ($runs as $run) {
            $this->stamp($run, 'aaa');
        }

        $this->artisan('study:verify', ['--study' => 'dummy'])->expectsOutput('No violations.')->assertSuccessful();

        $this->stamp($runs[0], 'bbb');

        $this->assertSame(['Batch A: runs differ in commit'], collect(app(IntegrityCheck::class)->run('dummy'))->pluck('message')
            ->map(fn (string $message) => explode(' (', $message)[0])->all());
        $this->artisan('study:verify', ['--study' => 'dummy'])->expectsOutputToContain('Batch A')->assertFailed();
    }

    public function test_it_exports_with_its_own_design_and_columns(): void
    {
        $this->plan();
        $path = $this->temporaryPath();

        app(StudyExport::class)->write(Project::orderBy('id')->get(), $path);

        $zip = new ZipArchive;
        $zip->open($path);
        $this->assertNotFalse($zip->getFromName('study/dummy/study.json'));
        $header = strtok($zip->getFromName('runs.csv'), "\n");
        $this->assertStringContainsString('arm', $header);
        $this->assertStringContainsString('scenario', $header);
        $this->assertStringNotContainsString('focus profile', $header);
        $this->assertCount(21, array_filter(explode("\n", $zip->getFromName('participants.csv'))), 'header and 5 agents of each of the 4 runs');
    }

    public function test_a_given_up_run_is_replaced_by_the_same_plan_and_no_longer_counts(): void
    {
        $runs = $this->plan();
        $original = $runs[0];
        app(GiveUp::class)->mark($original);

        $this->assertSame(1, Livewire::test(StandardDashboard::class, ['study' => 'dummy'])->viewData('report')['totals']['given_up']);

        $replacement = app(ReplaceRun::class)->replace($original);

        $planned = (new DummyStudy)->plan('A')[0];
        $this->assertSame($planned->withAttempt(2)->uuid(), $replacement->project->uuid);
        $this->assertSame($planned->withAttempt(2)->key(), $replacement->key);
        $this->assertSame($original->experts->pluck('id')->all(), $replacement->project->experts->pluck('id')->all());
        $this->assertSame($this->tagsOf($original), $this->tagsOf($replacement->project));
        $this->assertSame(1, StudyEvent::where('kind', 'run_replaced')->where('project_id', $original->id)->count());

        $totals = Livewire::test(StandardDashboard::class, ['study' => 'dummy'])->viewData('report')['totals'];
        $this->assertSame(['total' => 4, 'done' => 0, 'started' => 0, 'open' => 4, 'given_up' => 0], $totals);
    }

    /** The only things outside the study that may name a main-study notion: a legacy tag name and legacy file keys. */
    public function test_nothing_generic_knows_the_main_study(): void
    {
        $generic = [
            ...glob(app_path('Services/Study/{Planning,Control,Progress,Verify,Watch}/*.php'), GLOB_BRACE),
            ...glob(app_path('Services/StudyExport/*.php')),
            ...glob(app_path('Console/Commands/Study/*.php')),
            ...glob(app_path('Services/Study/*.php')),
            app_path('Livewire/Study/StandardDashboard.php'),
            app_path('Livewire/Study/ProgressPage.php'),
            ...glob(resource_path('views/study/{dashboard,page}.blade.php'), GLOB_BRACE),
            ...glob(resource_path('views/study/partials/*.blade.php')),
        ];
        // file => the lines that may contain a main-study word: the batch tag keeps the name `scenario`, old feed files and events too.
        $allowed = [
            'OpenBatches.php' => ['scenario'],
            'BatchFeed.php' => ['scenario'],
            'Alerts.php' => ['scenario_done'],
        ];
        $found = [];

        foreach ($generic as $file) {
            foreach (file($file) as $number => $line) {
                $line = str_replace($allowed[basename($file)] ?? [], '', $line);

                if (preg_match('/focus|duo|block|\bPot\b|scenario|subgroup/i', $line) === 1) {
                    $found[] = basename($file).':'.($number + 1).': '.trim($line);
                }
            }
        }

        $this->assertSame([], $found);
        $this->assertNotEmpty($generic);
    }

    /** @return list<Project> the four planned runs, ordered by id: A1, A2, B1, B2 */
    private function plan(): array
    {
        $planning = app(StudyPlanning::class);
        $planning->apply($planning->prepare(new DummyStudy, ['A', 'B']), $this->admin);

        return Project::orderBy('id')->get()->all();
    }

    /** @param  list<Project>  $runs @return list<int> */
    private function idsOf(array $runs, string $batch): array
    {
        return array_values(array_map(fn (Project $run) => $run->id, array_filter($runs, fn (Project $run) => str_contains($run->title, "Dummy {$batch}"))));
    }

    /** @return list<int> */
    private function pushedIds(): array
    {
        return Queue::pushed(RunStudyProject::class)->map(fn (RunStudyProject $job) => $job->projectId)->values()->all();
    }

    /** @param  list<int>  $ids  every turn of the run spoken */
    private function finish(array $ids): void
    {
        foreach ($ids as $id) {
            foreach ([1, 2] as $turn) {
                JobLog::create([
                    'job_class' => 'App\Discussion\TurnRunner', 'project_id' => $id, 'status' => 'success', 'started_at' => now(),
                    'finished_at' => now(), 'turn_index' => $turn, 'expert_id' => Expert::factory()->create()->id, 'words' => 10,
                ]);
            }
        }
    }

    private function stamp(Project $run, string $commit): void
    {
        $run->update(['run_config' => ['provenance' => ['commit' => $commit, 'dirty' => false, 'prompt_views' => 'p1'], 'model' => ['key' => 'm1', 'model' => 'm1']]]);
    }

    /** @return array<string, string> tag category => value */
    private function tagsOf(Project $run): array
    {
        return $run->tagValues()->with('category')->get()->mapWithKeys(fn ($value) => [$value->category->name => $value->name])->except([config('study.tags.superseded')])->sortKeys()->all();
    }
}

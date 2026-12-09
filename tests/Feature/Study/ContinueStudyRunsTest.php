<?php

namespace Tests\Feature\Study;

use App\Discussion\TurnRunner;
use App\Discussion\Values\JobStatus;
use App\Jobs\RunStudyProject;
use App\Models\Expert;
use App\Models\JobLog;
use App\Models\Project;
use App\Models\StudyEvent;
use App\Models\User;
use App\Services\Study\Control\GiveUp;
use App\Services\Study\Control\PauseFlag;
use App\Services\Study\Control\PauseSource;
use App\Services\Study\Control\RunHealth;
use App\Services\Study\Control\RunVerdict;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class ContinueStudyRunsTest extends TestCase
{
    use RefreshDatabase;
    use UsesTemporaryPauseFile;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
    }

    public function test_it_unmarks_queues_and_records_the_event_of_a_given_up_run(): void
    {
        $project = $this->givenUp(spoken: 3);

        $this->artisan('study:continue', ['projects' => [$project->id]])->assertSuccessful();

        $this->assertFalse(app(GiveUp::class)->isMarked($project));
        Queue::assertPushed(RunStudyProject::class, 1);
        Queue::assertPushed(RunStudyProject::class, fn (RunStudyProject $job) => $job->projectId === $project->id);

        $event = StudyEvent::where('kind', 'run_continued')->sole();
        $this->assertSame([$project->id, 'info', JobLog::max('id')], [$event->project_id, $event->level, $event->job_log_id]);
        $this->assertStringContainsString("Run {$project->id}", $event->message);
        $this->assertStringContainsString('3 spoken turns', $event->message);
    }

    /** Without the reset the 30 failed turns still in job_logs would give the run up again at its next failure. */
    public function test_a_failure_after_continuing_parks_at_ten_and_does_not_give_up(): void
    {
        $project = $this->givenUp(spoken: 0);
        $this->assertSame(RunVerdict::GiveUp, RunHealth::of($project->id)->failedVerdict());

        $this->artisan('study:continue', ['projects' => [$project->id]])->assertSuccessful();

        $this->assertSame(RunVerdict::Continue, RunHealth::of($project->id)->failedVerdict());
        foreach (range(1, 10) as $ignored) {
            $this->log($project, JobStatus::Failed, null);
        }
        $this->assertSame(RunVerdict::Park, RunHealth::of($project->id)->failedVerdict());
    }

    public function test_it_skips_runs_that_are_not_given_up(): void
    {
        $running = Project::factory()->create(['turn_budget' => 30]);

        $this->artisan('study:continue', ['projects' => [$running->id]])
            ->expectsOutputToContain("Skipped run {$running->id}: not given up.")
            ->assertSuccessful();

        Queue::assertNothingPushed();
        $this->assertSame(0, StudyEvent::count());
    }

    public function test_it_skips_a_finished_run_and_leaves_its_tag(): void
    {
        $finished = $this->givenUp(spoken: 2, budget: 2);

        $this->artisan('study:continue', ['projects' => [$finished->id]])
            ->expectsOutputToContain("Skipped run {$finished->id}: already finished.")
            ->assertSuccessful();

        Queue::assertNothingPushed();
        $this->assertTrue(app(GiveUp::class)->isMarked($finished));
        $this->assertSame(0, StudyEvent::count());
    }

    public function test_it_continues_a_group_and_only_its_given_up_runs(): void
    {
        $user = User::factory()->create();
        $group = $user->projectGroups()->create(['name' => 'Batch 1', 'position' => 0]);
        $failed = $this->givenUp(spoken: 1);
        $fine = Project::factory()->create(['turn_budget' => 30]);
        $outside = $this->givenUp(spoken: 1);
        foreach ([$failed, $fine] as $project) {
            $project->addContributingUser($user);
            DB::table('project_contributors')->where('project_id', $project->id)->update(['project_group_id' => $group->id]);
        }

        $this->artisan('study:continue', ['--group' => $group->id])->assertSuccessful();

        Queue::assertPushed(RunStudyProject::class, 1);
        Queue::assertPushed(RunStudyProject::class, fn (RunStudyProject $job) => $job->projectId === $failed->id);
        $this->assertTrue(app(GiveUp::class)->isMarked($outside));
    }

    public function test_the_summary_counts_and_a_pause_is_warned_about(): void
    {
        $failed = $this->givenUp(spoken: 1);
        $running = Project::factory()->create(['turn_budget' => 30]);
        app(PauseFlag::class)->pause('Key revoked', 'auth', PauseSource::Breaker);

        $this->artisan('study:continue', ['projects' => [$failed->id, $running->id]])
            ->expectsOutputToContain('Study is paused')
            ->expectsTable(['', ''], [['Continued', 1], ['Skipped, not given up', 1], ['Skipped, finished', 0]])
            ->assertSuccessful();
    }

    public function test_it_refuses_unknown_projects_and_no_arguments(): void
    {
        $this->artisan('study:continue', ['projects' => [999]])->assertFailed();
        $this->artisan('study:continue')->assertFailed();

        Queue::assertNothingPushed();
    }

    private function givenUp(int $spoken, int $budget = 30): Project
    {
        $project = Project::factory()->create(['turn_budget' => $budget]);
        for ($turn = 0; $turn < $spoken; $turn++) {
            $this->log($project, JobStatus::Success, 10, expert: true);
        }
        foreach (range(1, 30) as $ignored) {
            $this->log($project, JobStatus::Failed, null);
        }
        app(GiveUp::class)->mark($project);

        return $project;
    }

    private function log(Project $project, JobStatus $status, ?int $words, bool $expert = false): void
    {
        JobLog::create([
            'job_class' => TurnRunner::class, 'project_id' => $project->id, 'status' => $status, 'started_at' => now(),
            'words' => $words, 'expert_id' => $expert ? Expert::factory()->create()->id : null,
        ]);
    }
}

<?php

namespace Tests\Feature\Study;

use App\Discussion\Agents\SpeakAgent;
use App\Discussion\Agents\SummarizeAgent;
use App\Discussion\Agents\ThinkAgent;
use App\Discussion\TurnRunner;
use App\Events\JobLogged;
use App\Events\PipelineStageChanged;
use App\Jobs\RunStudyProject;
use App\Models\Expert;
use App\Models\JobLog;
use App\Models\Project;
use App\Services\Study\Control\BreakerTripped;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\Fakes\FakeAgents;
use Tests\TestCase;

/** The database refuses a second turn with the same index in one run, and a job that loses that race steps aside. */
class DuplicateTurnGuardTest extends TestCase
{
    use RefreshDatabase;
    use UsesTemporaryPauseFile;

    private Project $project;

    protected function setUp(): void
    {
        parent::setUp();

        Event::fake([PipelineStageChanged::class, JobLogged::class, BreakerTripped::class]);
        Queue::fake();

        FakeAgents::always(ThinkAgent::class, ['thought' => 'Ich will widersprechen.']);
        FakeAgents::always(SpeakAgent::class, ['contribution' => 'Ein kurzer Beitrag.', 'addressee' => null]);
        FakeAgents::always(SummarizeAgent::class, ['summary' => 'Zusammenfassung.']);

        $this->project = Project::factory()->create(['pipeline' => 'RoundRobinPipeline', 'turn_budget' => 3]);
        $this->project->addContributingExpert(Expert::factory()->create());
        $this->project->addContributingExpert(Expert::factory()->create());
    }

    public function test_the_same_turn_index_twice_in_one_run_is_refused(): void
    {
        $this->log($this->project->id, 1);

        $this->expectException(UniqueConstraintViolationException::class);
        $this->log($this->project->id, 1);
    }

    public function test_the_same_turn_index_in_two_runs_and_turns_without_an_index_are_fine(): void
    {
        $other = Project::factory()->create();

        $this->log($this->project->id, 1);
        $this->log($other->id, 1);
        $this->log($this->project->id, null);
        $this->log($this->project->id, null);

        $this->assertSame(4, JobLog::count());
    }

    public function test_the_migration_refuses_to_run_over_duplicates_and_leaves_the_data_alone(): void
    {
        Schema::table('job_logs', fn ($table) => $table->dropUnique('job_logs_project_turn_unique'));
        $this->log($this->project->id, 1);
        $this->log($this->project->id, 1);
        $this->log($this->project->id, 2);

        try {
            $this->migration()->up();
            $this->fail('The migration must throw over duplicates.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString("project_id={$this->project->id}, turn_index=1, count=2", $e->getMessage());
            $this->assertStringNotContainsString('turn_index=2', $e->getMessage());
        }

        $this->assertSame(3, JobLog::count());
    }

    public function test_down_restores_a_plain_index(): void
    {
        $this->migration()->down();

        $this->log($this->project->id, 1);
        $this->log($this->project->id, 1);

        $this->assertSame(2, JobLog::count());
        $this->assertContains('job_logs_project_turn_index', array_column(Schema::getIndexes('job_logs'), 'name'));
    }

    public function test_a_runner_that_loses_the_race_runs_no_turn_and_says_why(): void
    {
        $this->loseTheRace();

        $result = app(TurnRunner::class)->run($this->project);

        $this->assertTrue($result->stop);
        $this->assertSame(TurnRunner::TURN_TAKEN, $result->reason);
        $this->assertSame(1, JobLog::count());
        $this->assertSame(0, DB::table('messages')->count());
        $this->assertSame(0, DB::table('prompt_logs')->count());
    }

    public function test_a_job_that_loses_the_race_queues_no_successor_and_is_no_failure(): void
    {
        $this->loseTheRace();

        $job = (new RunStudyProject($this->project->id))->withFakeQueueInteractions();
        app()->call([$job, 'handle']);

        $job->assertNotFailed();
        $job->assertNotReleased();
        Queue::assertNothingPushed();
        $this->assertSame(0, DB::table('messages')->count());
        Event::assertNotDispatched(BreakerTripped::class);
    }

    /** Another job of the same run takes the next index between this one's read and its insert. */
    private function loseTheRace(): void
    {
        $fired = false;

        JobLog::creating(function (JobLog $log) use (&$fired) {
            if (! $fired) {
                $fired = true;
                DB::table('job_logs')->insert([
                    'job_class' => TurnRunner::class, 'project_id' => $log->project_id, 'status' => 'running',
                    'started_at' => now(), 'turn_index' => $log->turn_index, 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        });
    }

    private function log(int $projectId, ?int $turn): JobLog
    {
        return JobLog::create(['job_class' => 'x', 'project_id' => $projectId, 'status' => 'success', 'started_at' => now(), 'turn_index' => $turn]);
    }

    private function migration(): Migration
    {
        return require database_path('migrations/2026_12_09_000003_make_job_log_turn_index_unique.php');
    }
}

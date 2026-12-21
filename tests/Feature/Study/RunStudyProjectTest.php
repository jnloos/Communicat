<?php

namespace Tests\Feature\Study;

use App\Discussion\Agents\SpeakAgent;
use App\Discussion\Agents\SummarizeAgent;
use App\Discussion\Agents\ThinkAgent;
use App\Discussion\ModelDrifted;
use App\Discussion\Pipelines\UnknownPipeline;
use App\Discussion\TurnRunner;
use App\Discussion\Values\JobStatus;
use App\Events\JobLogged;
use App\Events\PipelineStageChanged;
use App\Jobs\RunStudyProject;
use App\Models\Expert;
use App\Models\JobLog;
use App\Models\Project;
use App\Models\PromptArchive;
use App\Models\PromptLog;
use App\Models\StudyEvent;
use App\Services\Study\Control\BreakerStreak;
use App\Services\Study\Control\BreakerTripped;
use App\Services\Study\Control\GiveUp;
use App\Services\Study\Control\PauseFlag;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Laravel\Ai\Exceptions\ProviderConnectionException;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Fakes\FakeAgents;
use Tests\TestCase;

class RunStudyProjectTest extends TestCase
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

    public function test_one_job_speaks_one_turn_and_queues_its_successor_at_once(): void
    {
        $job = $this->handle();

        $job->assertNotReleased();
        $job->assertNotFailed();
        $this->assertSame(1, JobLog::whereNotNull('words')->count());
        $this->assertSuccessorAfter(0);
    }

    public function test_a_spent_budget_ends_the_chain(): void
    {
        $this->project->update(['turn_budget' => 1]);
        $this->pastTurns(1, JobStatus::Success, words: 5);

        $job = $this->handle();

        $job->assertNotFailed();
        $this->assertSame(1, JobLog::count());
        Queue::assertNothingPushed();
    }

    public function test_a_job_finding_the_run_locked_does_nothing(): void
    {
        Cache::lock("study-run:{$this->project->id}", 10)->get();

        $job = $this->handle();

        $job->assertNotReleased();
        $this->assertSame(0, JobLog::count());
        Queue::assertNothingPushed();
    }

    public function test_a_given_up_run_is_not_continued(): void
    {
        app(GiveUp::class)->mark($this->project);

        $this->handle();

        $this->assertSame(0, JobLog::count());
        Queue::assertNothingPushed();
    }

    #[DataProvider('stalls')]
    public function test_an_infrastructure_error_backs_off_by_the_attempts(int $attempts, int $delay): void
    {
        FakeAgents::fails(SpeakAgent::class, new ProviderConnectionException('gateway down'));

        $job = $this->handle($attempts);

        $job->assertNotFailed();
        $job->assertReleased($delay);
        $this->assertSame(JobStatus::Interrupted, JobLog::latest('id')->first()->status);
        Queue::assertNothingPushed();
    }

    public static function stalls(): array
    {
        return ['first' => [1, 60], 'third' => [3, 240], 'capped' => [7, 900]];
    }

    #[DataProvider('failureStreaks')]
    public function test_a_failed_turn_retries_the_job_and_rests_every_tenth_attempt(int $attempts, int $delay): void
    {
        FakeAgents::fails(SpeakAgent::class, new RuntimeException('unreadable'));

        $job = $this->handle($attempts);

        $job->assertNotFailed();
        $job->assertReleased($delay);
        $this->assertFalse(app(GiveUp::class)->isMarked($this->project));
        Queue::assertNothingPushed();
    }

    /** The 30th releases at once: Laravel fails the job when it comes back past $tries. */
    public static function failureStreaks(): array
    {
        return ['1st' => [1, 0], '9th' => [9, 0], '10th rests' => [10, 3600], '11th' => [11, 0], '20th rests' => [20, 3600], '30th' => [30, 0]];
    }

    public function test_the_job_tries_max_attempts_times(): void
    {
        $this->assertSame(30, (new RunStudyProject($this->project->id))->tries);
    }

    public function test_running_out_of_attempts_gives_the_run_up_and_says_so(): void
    {
        (new RunStudyProject($this->project->id))->failed(new MaxAttemptsExceededException('too many attempts'));

        $this->assertTrue(app(GiveUp::class)->isMarked($this->project));
        $event = StudyEvent::where('kind', 'run_given_up')->where('project_id', $this->project->id)->sole();
        $this->assertSame('crit', $event->level);
        $this->assertStringContainsString('30', $event->message);
        Queue::assertNothingPushed();
    }

    /** The counting rule: a turn that spoke and then failed in Summarize is spoken, so a fresh job starts the count again. */
    public function test_a_turn_that_spoke_before_it_failed_starts_a_fresh_job(): void
    {
        FakeAgents::fails(SummarizeAgent::class, new RuntimeException('unreadable'));

        $job = $this->handle(9);

        $job->assertNotReleased();
        $this->assertSuccessorAfter(0);
    }

    /** A run caught in an outage is a victim, not waste: the trip must not count towards its give-up. */
    public function test_a_breaker_trip_in_the_turn_queues_a_fresh_job(): void
    {
        FakeAgents::fails(SpeakAgent::class, new RuntimeException('HTTP request returned status code 401: invalid key'));

        $job = $this->handle(29);

        $job->assertNotFailed();
        $job->assertNotReleased();
        $this->assertTrue(app(PauseFlag::class)->active());
        $this->assertFalse(app(GiveUp::class)->isMarked($this->project));
        $this->assertSuccessorAfter(0);
    }

    public function test_an_aborted_run_trips_the_breaker_and_waits_as_a_fresh_job(): void
    {
        FakeAgents::fails(SpeakAgent::class, new ModelDrifted('gpt-5-mini', 'gpt-5'));

        $job = $this->handle();

        $job->assertNotFailed();
        $this->assertTrue(app(PauseFlag::class)->active());
        Event::assertDispatched(BreakerTripped::class, fn (BreakerTripped $event) => $event->signal === 'abort' && $event->projectId === $this->project->id);
        $this->assertFalse(app(GiveUp::class)->isMarked($this->project));
        $this->assertSuccessorAfter(0);
    }

    public function test_an_unexpected_exception_counts_and_fails_the_job(): void
    {
        $this->project->update(['pipeline' => 'NoSuchPipeline']);
        $job = (new RunStudyProject($this->project->id))->withFakeQueueInteractions();

        try {
            $this->perform($job);
            $this->fail('The exception was swallowed.');
        } catch (UnknownPipeline $e) {
            $this->assertStringContainsString('Unknown pipeline', $e->getMessage());
        }

        $job->assertFailed();
        $this->assertSame(1, app(BreakerStreak::class)->count());
        Queue::assertNothingPushed();
    }

    public function test_a_spoken_turn_resets_the_streak(): void
    {
        app(BreakerStreak::class)->increment();

        $this->handle();

        $this->assertSame(0, app(BreakerStreak::class)->count());
    }

    /** A dead worker's job comes back after retry_after with one attempt more: its turn counts like a failed one. */
    public function test_a_turn_left_running_by_a_dead_worker_is_closed(): void
    {
        $dead = JobLog::create([
            'job_class' => TurnRunner::class,
            'project_id' => $this->project->id,
            'status' => JobStatus::Running,
            'started_at' => now(),
            'turn_index' => 1,
        ]);
        FakeAgents::fails(SpeakAgent::class, new ProviderConnectionException('gateway down'));

        $this->handle(2)->assertReleased(120);

        $this->assertSame(JobStatus::Interrupted, $dead->fresh()->status);
        $this->assertSame(RunStudyProject::ABANDONED, $dead->fresh()->error);
    }

    public function test_a_finished_run_packs_its_prompts_at_once(): void
    {
        if (! PromptArchive::available()) {
            $this->markTestSkipped('ext-zstd is missing.');
        }

        $this->project->update(['turn_budget' => 1]);
        $this->pastTurns(1, JobStatus::Success, words: 5);
        $log = PromptLog::create(['job_log_id' => JobLog::sole()->id, 'model' => 'm', 'prompt' => 'Der ganze Prompt.', 'response' => 'r']);

        $this->handle()->assertNotFailed();

        $log->refresh();
        $this->assertSame('', $log->prompt);
        $this->assertSame('Der ganze Prompt.', $log->prompt_text);
        $this->assertSame($this->project->id, PromptArchive::sole()->project_id);
    }

    public function test_a_deleted_project_ends_the_chain_quietly(): void
    {
        $job = (new RunStudyProject($this->project->id))->withFakeQueueInteractions();
        $this->project->delete();

        $this->perform($job);

        $job->assertNotFailed();
        $job->assertNotReleased();
        Queue::assertNothingPushed();
    }

    public function test_it_lands_on_the_study_queue(): void
    {
        RunStudyProject::dispatch($this->project->id);

        Queue::connection('study')->assertPushedOn('study', RunStudyProject::class);
    }

    /** DatabaseQueue::pop fails a job whose reservation hit a locked database; the chain must go on. */
    public function test_a_job_failed_while_being_reserved_queues_the_run_again(): void
    {
        $job = new RunStudyProject($this->project->id);

        $job->failed(new QueryException('sqlite', 'update "jobs"', [], new PDOException('SQLSTATE[HY000]: General error: 5 database is locked')));

        Queue::assertPushed(RunStudyProject::class, fn (RunStudyProject $pushed) => $pushed->projectId === $this->project->id);
    }

    public function test_any_other_failure_ends_the_chain(): void
    {
        $job = new RunStudyProject($this->project->id);

        $job->failed(new RuntimeException("Project {$this->project->id} stopped: unknown"));

        Queue::assertNothingPushed();
    }

    private function handle(int $attempts = 1): RunStudyProject
    {
        $job = (new RunStudyProject($this->project->id))->withFakeQueueInteractions();
        $job->job->attempts = $attempts;
        $this->perform($job);

        return $job;
    }

    private function perform(RunStudyProject $job): void
    {
        app()->call([$job, 'handle']);
    }

    private function assertSuccessorAfter(int $seconds): void
    {
        Queue::assertPushed(RunStudyProject::class, 1);
        Queue::assertPushed(RunStudyProject::class, fn (RunStudyProject $job) => $job->projectId === $this->project->id && (int) $job->delay === $seconds);
    }

    private function pastTurns(int $count, JobStatus $status, ?int $words = null): void
    {
        for ($i = 0; $i < $count; $i++) {
            JobLog::create([
                'job_class' => TurnRunner::class,
                'project_id' => $this->project->id,
                'status' => $status,
                'started_at' => now(),
                'finished_at' => now(),
                'turn_index' => (int) JobLog::max('turn_index') + 1,
                'expert_id' => $words === null ? null : $this->project->contributingExperts()->first()->id,
                'words' => $words,
            ]);
        }
    }
}

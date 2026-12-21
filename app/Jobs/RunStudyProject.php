<?php

namespace App\Jobs;

use App\Discussion\AbortsRun;
use App\Discussion\Logging\PromptArchiver;
use App\Discussion\TransientFailure;
use App\Discussion\TurnRunner;
use App\Discussion\Values\JobStatus;
use App\Models\JobLog;
use App\Models\Project;
use App\Services\Study\Control\CircuitBreaker;
use App\Services\Study\Control\GiveUp;
use App\Services\Study\Control\PauseFlag;
use App\Services\Study\Watch\Alerts;
use App\Services\Study\Watch\Notifier;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Support\Facades\Cache;
use RuntimeException;
use Throwable;

/**
 * Runs one turn of a study run on the `study` queue and queues the next turn.
 * A failed turn releases the job, so attempts() counts failures until failed() gives the run up.
 */
class RunStudyProject implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public const CONNECTION = 'study';

    /** job_logs.error of a turn a dead worker or a timeout left running, closed by the run's next job. */
    public const ABANDONED = 'abandoned: the worker died or the turn timed out';

    /** Longest backoff in seconds after an infrastructure interruption; QueuedRuns tells a backoff from a park by it. */
    public const MAX_BACKOFF = 900;

    /** Failed turns in a row before the run is given up. */
    public int $tries;

    public int $timeout;

    public function __construct(public int $projectId)
    {
        $this->tries = config('study.run.max_attempts');
        $this->timeout = config('study.run.turn_timeout');
        $this->onConnection(self::CONNECTION)->onQueue(self::CONNECTION);
    }

    public function handle(): void
    {
        $project = Project::find($this->projectId);

        // A deleted run, or a queue:retry of one that was given up: the chain ends here.
        if ($project === null || app(GiveUp::class)->isMarked($project)) {
            return;
        }

        // Not WithoutOverlapping: its dontRelease() would drop the successor if another worker
        // took it before this job left the middleware, and the chain would end silently.
        $lock = Cache::lock("study-run:{$this->projectId}", config('study.run.lock_seconds'));

        // Another job holds the run and queues its own successor.
        if (! $lock->get()) {
            return;
        }

        try {
            $this->turn($project);
        } finally {
            $lock->release();
        }
    }

    /**
     * Out of attempts: give the run up. A transient failure before handle() (locked queue DB)
     * re-queues the run; a bug ends the chain.
     */
    public function failed(?Throwable $e): void
    {
        if ($e instanceof MaxAttemptsExceededException && ($project = Project::find($this->projectId)) !== null) {
            app(GiveUp::class)->mark($project);
            app(Notifier::class)->send(app(Alerts::class)->runGivenUp($project, $this->tries));
        } elseif ($e !== null && TransientFailure::is($e)) {
            self::dispatch($this->projectId);
        }
    }

    private function turn(Project $project): void
    {
        $breaker = app(CircuitBreaker::class);
        $this->closeAbandonedTurns();

        try {
            $result = app(TurnRunner::class)->run($project);
        } catch (AbortsRun $e) {
            $breaker->aborted($this->projectId, $e);
            $this->again(0); // the breaker paused the study: this run waits as a fresh job

            return;
        } catch (Throwable $e) {
            // Thrown outside the turn's own try, e.g. a broadcast or a locked database while opening the job log.
            if (TransientFailure::is($e)) {
                $breaker->turnFailed($this->projectId, null);
                $this->again($this->interruptionDelay());

                return;
            }

            // A bug: the run's chain ends in failed_jobs, study:queue restores it after the fix.
            $breaker->unexpected($this->projectId);
            $this->fail($e);

            throw $e;
        }

        if (! $result->stop) {
            $breaker->turnSpoken();
            self::dispatch($this->projectId);

            return;
        }

        if ($result->reason === TurnRunner::TURN_BUDGET) {
            app(PromptArchiver::class)->archiveRun($this->projectId);

            return;
        }

        // The run's other job won the turn index and owns the chain.
        if ($result->reason === TurnRunner::TURN_TAKEN) {
            return;
        }

        if (! in_array($result->reason, [JobStatus::Failed->value, JobStatus::Interrupted->value], true)) {
            $this->fail(new RuntimeException("Project {$this->projectId} stopped: {$result->reason}"));

            return;
        }

        $log = JobLog::where('project_id', $this->projectId)->latest('id')->first();
        $breaker->turnFailed($this->projectId, $log);

        // The counting rule: a turn that spoke before it failed is spoken, so the count starts afresh.
        if ($log?->words !== null) {
            self::dispatch($this->projectId);

            return;
        }

        // A model failure says nothing about the next turn; an infrastructure one needs time.
        $this->again($result->reason === JobStatus::Failed->value ? 0 : $this->interruptionDelay());
    }

    /**
     * Releases this job so attempts() counts failed turns in a row, parking every park_every attempts.
     * During a study pause it re-queues fresh, so the outage never counts toward give-up.
     */
    private function again(int $delay): void
    {
        if (app(PauseFlag::class)->active()) {
            self::dispatch($this->projectId);

            return;
        }

        $attempts = $this->attempts();
        $park = $attempts < $this->tries && $attempts % config('study.run.park_every') === 0;

        $this->release($park ? config('study.run.park_seconds') : $delay);
    }

    /** 60 s doubling per attempt, at most MAX_BACKOFF. Not named backoff(): Laravel reads a job's backoff() on dispatch. */
    private function interruptionDelay(): int
    {
        return min(60 * 2 ** (max($this->attempts(), 1) - 1), self::MAX_BACKOFF);
    }

    /**
     * A worker that died mid-turn, or a turn past its timeout, left its job log running.
     * The lock proves no turn of this run is alive, so the row is dead: close it as interrupted.
     */
    private function closeAbandonedTurns(): void
    {
        JobLog::where('project_id', $this->projectId)
            ->where('status', JobStatus::Running)
            ->update(['status' => JobStatus::Interrupted, 'finished_at' => now(), 'error' => self::ABANDONED]);
    }
}

<?php

namespace App\Services\Study\Control;

use App\Discussion\Values\JobStatus;
use App\Models\JobLog;
use App\Models\StudyEvent;

/**
 * How badly one run is stuck, read from its newest job_logs rows. Every turn is a job
 * of its own, so attempts() knows nothing; job_logs survives restarts and is the truth.
 * A turn counts as spoken when it has words (the counting rule in CLAUDE.md), so a turn
 * that spoke and then failed in Summarize breaks every chain.
 */
final readonly class RunHealth
{
    /** job_logs.error of a turn a dead worker or a timeout left running, closed by the run's next job. */
    public const ABANDONED = 'abandoned: the worker died or the turn timed out';

    /** Longest backoff in seconds; QueuedRuns tells a backoff from a park by it. */
    public const MAX_BACKOFF = 900;

    private function __construct(
        /** Newest turns in a row that failed without speaking. */
        public int $failedInARow,
        /** Newest turns in a row that were abandoned mid-turn. */
        public int $abandonedInARow,
        /** Newest turns in a row without words: failed, interrupted, abandoned, a jev_outage halt. */
        public int $stalledInARow,
    ) {}

    public static function of(int $projectId): self
    {
        // study:continue records the newest job_logs id; older rows belong to the budget the run used up.
        $reset = (int) StudyEvent::where('project_id', $projectId)->where('kind', 'run_continued')->max('job_log_id');

        $rows = JobLog::where('project_id', $projectId)
            ->where('id', '>', $reset)
            ->latest('id')
            ->limit(self::lookback())
            ->get(['status', 'words', 'error']);

        $silent = $rows->takeWhile(fn (JobLog $log) => $log->words === null);

        return new self(
            failedInARow: $silent->takeWhile(fn (JobLog $log) => $log->status === JobStatus::Failed)->count(),
            abandonedInARow: $silent->takeWhile(fn (JobLog $log) => $log->error === self::ABANDONED)->count(),
            stalledInARow: $silent->count(),
        );
    }

    /** How many rows are read: enough for the largest give-up limit, or that chain could never reach it. */
    public static function lookback(): int
    {
        return max(config('study.run.max_failed_in_a_row'), config('study.run.max_abandoned_in_a_row')) * (config('study.run.max_parks') + 1);
    }

    /**
     * Only model failures and dead turns count; an infrastructure interruption or a Jev outage never does.
     * The caller never acts on Park or GiveUp while the study is paused.
     */
    public function failedVerdict(): RunVerdict
    {
        return self::verdict($this->failedInARow, config('study.run.max_failed_in_a_row'));
    }

    public function abandonedVerdict(): RunVerdict
    {
        return self::verdict($this->abandonedInARow, config('study.run.max_abandoned_in_a_row'));
    }

    /** Park at every multiple of the limit, give up once the last park is used. */
    private static function verdict(int $inARow, int $limit): RunVerdict
    {
        return match (true) {
            $inARow >= $limit * (config('study.run.max_parks') + 1) => RunVerdict::GiveUp,
            $inARow > 0 && $inARow % $limit === 0 => RunVerdict::Park,
            default => RunVerdict::Continue,
        };
    }

    /** 60 s doubling per stalled turn, at most 15 minutes. */
    public function backoffSeconds(): int
    {
        return min(60 * 2 ** (max($this->stalledInARow, 1) - 1), self::MAX_BACKOFF);
    }
}

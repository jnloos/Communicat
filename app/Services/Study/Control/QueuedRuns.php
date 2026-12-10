<?php

namespace App\Services\Study\Control;

use App\Jobs\RunStudyProject;
use Illuminate\Support\Facades\DB;

/**
 * Thesis study, see docs/study.md.
 *
 * Which runs really have a job row on the study queue, waiting, delayed or
 * reserved. A unique lock alone does not prove that: a job failed while it was
 * being reserved keeps its lock but has no row, and its chain is gone.
 *
 * shortcut: reads the database queue's table; upgrade if the study queue moves to Redis.
 */
final class QueuedRuns
{
    /** @return array<int, true> project id => true */
    public function ids(): array
    {
        return $this->read(fn ($rows) => $rows);
    }

    /**
     * Runs whose job row a worker can take now or has taken: available, or reserved. A parked
     * run waits as a delayed row and is not among them.
     *
     * @return array<int, true> project id => true
     */
    public function active(): array
    {
        $horizon = $this->horizon();

        return $this->read(fn ($rows) => $rows->where(fn ($row) => $row->where('available_at', '<=', $horizon)->orWhereNotNull('reserved_at')));
    }

    /**
     * Runs that wait as a delayed row beyond any backoff: the complement of active().
     *
     * @return array<int, true> project id => true
     */
    public function parked(): array
    {
        $horizon = $this->horizon();

        return $this->read(fn ($rows) => $rows->where('available_at', '>', $horizon)->whereNull('reserved_at'));
    }

    /** A backoff (at most 15 min, RunHealth) still counts as active; only a park waits longer. */
    private function horizon(): int
    {
        return now()->addSeconds(RunHealth::MAX_BACKOFF + 60)->timestamp;
    }

    /** @param  callable(\Illuminate\Database\Query\Builder): \Illuminate\Database\Query\Builder  $filter */
    private function read(callable $filter): array
    {
        $config = config('queue.connections.'.RunStudyProject::CONNECTION);

        return $filter(DB::connection($config['connection'] ?? null)->table($config['table'])
            ->where('queue', $config['queue']))
            ->pluck('payload')
            ->map(fn (string $payload) => self::projectIdIn($payload))
            ->filter()
            ->mapWithKeys(fn (int $id) => [$id => true])
            ->all();
    }

    /** The project id inside a serialised RunStudyProject payload. */
    public static function projectIdIn(string $payload): ?int
    {
        return preg_match('/projectId\\\\?";i:(\d+);/', $payload, $match) ? (int) $match[1] : null;
    }
}

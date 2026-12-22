<?php

namespace App\Services\Study\Control;

use App\Jobs\RunStudyProject;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Runs with a job row on the study queue (waiting, delayed or reserved); a run without one has no chain. Reads the
 * database queue table directly, so it breaks if the study queue moves to Redis.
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

    /** @return array<int, int> project id => unix time from which a worker can take its job; in the future for a parked or backing-off run */
    public function availableAt(): array
    {
        return $this->rows()->pluck('available_at', 'payload')
            ->mapWithKeys(fn ($at, string $payload) => [(int) self::projectIdIn($payload) => (int) $at])
            ->except(0)
            ->all();
    }

    /** A backoff (at most 15 min, RunStudyProject) still counts as active; only a park waits longer. */
    private function horizon(): int
    {
        return now()->addSeconds(RunStudyProject::MAX_BACKOFF + 60)->timestamp;
    }

    /** @param  callable(Builder): Builder  $filter */
    private function read(callable $filter): array
    {
        return $filter($this->rows())
            ->pluck('payload')
            ->map(fn (string $payload) => self::projectIdIn($payload))
            ->filter()
            ->mapWithKeys(fn (int $id) => [$id => true])
            ->all();
    }

    private function rows(): Builder
    {
        $config = config('queue.connections.'.RunStudyProject::CONNECTION);

        return DB::connection($config['connection'] ?? null)->table($config['table'])->where('queue', $config['queue']);
    }

    /** The project id inside a serialised RunStudyProject payload. */
    public static function projectIdIn(string $payload): ?int
    {
        return preg_match('/projectId\\\\?";i:(\d+);/', $payload, $match) ? (int) $match[1] : null;
    }
}

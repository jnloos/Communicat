<?php

namespace App\Services\Study\Control;

use App\Models\Project;
use App\Services\Study\Studies\Studies;
use App\Services\Study\StudyRuns;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Thesis study, see docs/study.md.
 *
 * The runs of a study by batch tag, for the batch feed. Open as QueueRuns::open() defines it. The order of batches
 * is the order of Study::batches(); a batch the study does not list (or a study that is not registered) sorts after
 * the listed ones by the natural order of the tag value (S02 before S10).
 */
class OpenBatches
{
    public function __construct(private readonly QueueRuns $queueRuns) {}

    /**
     * The first batch after $after that has open runs.
     *
     * @param  list<string>|null  $only  only these batches count; null for every batch
     * @return array{0: string, 1: list<int>}|null batch and the ids of its open runs
     */
    public function next(string $study, ?string $after = null, ?array $only = null): ?array
    {
        $open = $this->open($study, $only);
        $compare = $this->comparator($study);
        uksort($open, $compare);

        foreach ($open as $batch => $ids) {
            if ($after === null || $compare((string) $batch, $after) > 0) {
                return [(string) $batch, $ids];
            }
        }

        return null;
    }

    /**
     * @param  list<string>|null  $only  only these batches count; null for every batch
     * @return list<int> ids of the open runs of every batch up to and including $batch
     */
    public function openUpTo(string $study, string $batch, ?array $only = null): array
    {
        $ids = [];
        $compare = $this->comparator($study);

        foreach ($this->open($study, $only) as $of => $open) {
            if ($compare((string) $of, $batch) <= 0) {
                array_push($ids, ...$open);
            }
        }

        return $ids;
    }

    /** @return \Closure(string|int, string|int): int orders batch labels by Study::batches(), unlisted ones last by natural order */
    private function comparator(string $study): \Closure
    {
        $rank = array_flip(Studies::find($study)?->batches() ?? []);

        return fn (string|int $a, string|int $b): int => ($rank[$a] ?? PHP_INT_MAX) <=> ($rank[$b] ?? PHP_INT_MAX)
            ?: strnatcmp((string) $a, (string) $b);
    }

    /** @return list<int> every run of the batch, finished or not */
    public function runs(string $study, string $batch): array
    {
        return array_keys(array_filter($this->batchOf($this->runsOf($study)), fn (string $of) => $of === $batch));
    }

    /**
     * @param  list<string>|null  $only
     * @return array<string, list<int>> batch => open run ids, by id
     */
    private function open(string $study, ?array $only): array
    {
        $runs = $this->runsOf($study);
        $batchOf = $this->batchOf($runs);
        $open = [];

        foreach ($this->queueRuns->open($runs) as $project) {
            if (isset($batchOf[$project->id]) && ($only === null || in_array($batchOf[$project->id], $only, true))) {
                $open[$batchOf[$project->id]][] = $project->id;
            }
        }

        return $open;
    }

    /**
     * Only what the feed needs (id, budget): it asks every minute, and the whole study is 4,608 runs.
     *
     * @return Collection<int, Project>
     */
    private function runsOf(string $study): Collection
    {
        return StudyRuns::of($study)->orderBy('id')->get(['id', 'turn_budget']);
    }

    /**
     * @param  Collection<int, Project>  $runs
     * @return array<int, string> project id => batch tag value, runs without one are absent
     */
    private function batchOf(Collection $runs): array
    {
        return DB::table('taggables')
            ->join('tag_values', 'tag_values.id', '=', 'taggables.tag_value_id')
            ->where('taggables.taggable_type', (new Project)->getMorphClass())
            ->whereIn('taggables.tag_category_id', StudyRuns::categoryIds('batch'))
            ->whereIn('taggables.taggable_id', $runs->modelKeys())
            ->pluck('tag_values.name', 'taggables.taggable_id')
            ->all();
    }
}

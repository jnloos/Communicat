<?php

namespace App\Services\Study\Control;

use App\Models\Project;
use App\Services\Study\StudyRuns;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Thesis study, see docs/study.md.
 *
 * The runs of a study by scenario tag, for the scenario feed. Open as QueueRuns::open() defines it.
 */
class OpenScenarios
{
    public function __construct(private readonly QueueRuns $queueRuns) {}

    /**
     * The first scenario after $after (natural order of the tag value, S02 before S10) that has open runs.
     *
     * @return array{0: string, 1: list<int>}|null scenario and the ids of its open runs
     */
    public function next(string $study, ?string $after = null): ?array
    {
        $open = $this->open($study);
        uksort($open, strnatcmp(...));

        foreach ($open as $scenario => $ids) {
            if ($after === null || strnatcmp((string) $scenario, $after) > 0) {
                return [(string) $scenario, $ids];
            }
        }

        return null;
    }

    /** @return list<int> ids of the open runs of every scenario up to and including $scenario */
    public function openUpTo(string $study, string $scenario): array
    {
        $ids = [];

        foreach ($this->open($study) as $of => $open) {
            if (strnatcmp((string) $of, $scenario) <= 0) {
                array_push($ids, ...$open);
            }
        }

        return $ids;
    }

    /** @return list<int> every run of the scenario, finished or not */
    public function runs(string $study, string $scenario): array
    {
        return array_keys(array_filter($this->scenarioOf($this->runsOf($study)), fn (string $of) => $of === $scenario));
    }

    /** @return array<string, list<int>> scenario => open run ids, by id */
    private function open(string $study): array
    {
        $runs = $this->runsOf($study);
        $scenarioOf = $this->scenarioOf($runs);
        $open = [];

        foreach ($this->queueRuns->open($runs) as $project) {
            if (isset($scenarioOf[$project->id])) {
                $open[$scenarioOf[$project->id]][] = $project->id;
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
     * @return array<int, string> project id => scenario tag value, runs without one are absent
     */
    private function scenarioOf(Collection $runs): array
    {
        return DB::table('taggables')
            ->join('tag_values', 'tag_values.id', '=', 'taggables.tag_value_id')
            ->where('taggables.taggable_type', (new Project)->getMorphClass())
            ->whereIn('taggables.tag_category_id', StudyRuns::categoryIds('scenario'))
            ->whereIn('taggables.taggable_id', $runs->modelKeys())
            ->pluck('tag_values.name', 'taggables.taggable_id')
            ->all();
    }
}

<?php

namespace App\Services\Study\Studies\Main;

use App\Discussion\Metrics\SpokenTurns;
use App\Models\Expert;
use App\Models\Project;
use App\Models\TagCategory;
use App\Models\TagScope;
use App\Models\TagValue;
use App\Services\Tags\TagNames;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Thesis study, see docs/study.md.
 *
 * What the main dashboard adds to the generic progress: the focus x duo grid per pipeline and the focus persona's
 * turn share per attribute level. A main run is a project tagged with the `focus profile` category; its grid
 * position comes from that tag and `duo profile`.
 */
class MainProgress
{
    public function __construct(private readonly SpokenTurns $spokenTurns) {}

    /**
     * @param  Collection<int, array<string, mixed>>  $runs  the generic report's runs (id, pipeline, state)
     * @return array{missing: list<string>, rows: array<int, string>, columns: array<int, string>, grids: array, shares: array}
     */
    public function read(Collection $runs): array
    {
        $categories = $this->categories();
        $missing = array_keys(array_filter($categories, fn ($category) => $category === null));

        if ($missing !== []) {
            return ['missing' => array_map(fn (string $key) => ['focus' => MainRun::FOCUS_CATEGORY, 'duo' => MainRun::DUO_CATEGORY][$key], $missing), 'rows' => [], 'columns' => [], 'grids' => [], 'shares' => []];
        }

        // A main cell is a run with a focus tag; any other run of the study stays out of the grid.
        $cells = $this->tagsOfCells($categories, $runs->pluck('id')->all());
        $runs = $runs->filter(fn (array $run) => isset($cells[$run['id']]))
            ->map(fn (array $run) => $run + ['focus' => $cells[$run['id']]['focus'], 'duo' => $cells[$run['id']]['duo'] ?? null])
            ->values();
        $done = Project::whereKey($runs->where('state', 'done')->pluck('id')->all())->get(['id', 'pipeline', 'turn_budget']);

        return [
            'missing' => [],
            'rows' => $categories['focus']->values->pluck('name', 'id')->all(),
            'columns' => $categories['duo']->values->pluck('name', 'id')->all(),
            'grids' => $this->grids($runs),
            'shares' => $this->shares($done, $runs, $categories),
        ];
    }

    /**
     * The focus persona's turn share (percent) per pipeline, profile (focus, duo) and attribute (S, G, E) at + and −,
     * over the finished runs: a live view of what eval/confirmatory.py tests, but averaged over runs, without
     * run-level pairing and without a test.
     *
     * @param  Collection<int, Project>  $done
     * @param  Collection<int, array<string, mixed>>  $runs
     * @return array<string, array<string, array<string, array{plus: float|null, minus: float|null, diff: float|null}>>> pipeline => focus|duo => attribute => means
     */
    private function shares(Collection $done, Collection $runs, array $categories): array
    {
        if ($done->isEmpty()) {
            return [];
        }

        $focusCategories = TagCategory::ofScope(TagScope::Persona)->get()
            ->filter(fn (TagCategory $category) => TagNames::same($category->name, MainPersona::FOCUS_CATEGORY))->modelKeys();
        $focusExperts = DB::table('taggables')->where('taggable_type', (new Expert)->getMorphClass())
            ->whereIn('tag_value_id', TagValue::whereIn('tag_category_id', $focusCategories)->where('name', 'true')->select('id'))
            ->select('taggable_id');
        $all = $this->spokenTurns->counts($done);
        $focus = $this->spokenTurns->counts($done, $focusExperts);
        $names = ['focus' => $categories['focus']->values->pluck('name', 'id'), 'duo' => $categories['duo']->values->pluck('name', 'id')];
        $groups = [];

        foreach ($runs->whereIn('id', $done->modelKeys()) as $run) {
            $share = 100 * ($focus[$run['id']] ?? 0) / max(1, $all[$run['id']] ?? 0);

            foreach ($names as $who => $profiles) {
                preg_match_all('/([SGE])([+−-])/u', (string) ($profiles[$run[$who]] ?? ''), $signs, PREG_SET_ORDER);

                foreach ($signs as [, $attribute, $sign]) {
                    $groups[$run['pipeline']][$who][$attribute][$sign === '+' ? 'plus' : 'minus'][] = $share;
                }
            }
        }

        $mean = fn (?array $values) => $values === null ? null : array_sum($values) / count($values);

        return array_map(fn (array $byWho) => array_map(fn (array $byAttribute) => array_map(function (array $levels) use ($mean) {
            $plus = $mean($levels['plus'] ?? null);
            $minus = $mean($levels['minus'] ?? null);

            return ['plus' => $plus, 'minus' => $minus, 'diff' => $plus === null || $minus === null ? null : $plus - $minus];
        }, $byAttribute), $byWho), $groups);
    }

    /** @return array{focus: TagCategory|null, duo: TagCategory|null} matched by name like everywhere else */
    private function categories(): array
    {
        $all = TagCategory::ofScope(TagScope::Project)
            ->with(['values' => fn ($query) => $query->orderBy('position')->orderBy('id')])
            ->get();
        $named = fn (string $name) => $all->first(fn (TagCategory $category) => TagNames::same($category->name, $name));

        return ['focus' => $named(MainRun::FOCUS_CATEGORY), 'duo' => $named(MainRun::DUO_CATEGORY)];
    }

    /**
     * @param  list<int>  $projectIds
     * @return Collection<int, array<string, int>> project id => [focus|duo => tag value id], cells only
     */
    private function tagsOfCells(array $categories, array $projectIds): Collection
    {
        $keyOf = collect($categories)->filter()->mapWithKeys(fn (TagCategory $category, string $key) => [$category->id => $key]);

        return DB::table('taggables')
            ->where('taggable_type', (new Project)->getMorphClass())
            ->whereIn('tag_category_id', $keyOf->keys())
            ->whereIn('taggable_id', $projectIds)
            ->get(['taggable_id', 'tag_category_id', 'tag_value_id'])
            ->groupBy('taggable_id')
            ->map(fn (Collection $rows) => $rows->mapWithKeys(fn ($row) => [$keyOf[$row->tag_category_id] => (int) $row->tag_value_id])->all())
            ->filter(fn (array $cell) => isset($cell['focus']));
    }

    /** pipeline => focus value id => duo value id => counts per state */
    private function grids(Collection $runs): array
    {
        $grids = [];

        foreach ($runs as $run) {
            $cell = &$grids[$run['pipeline']][$run['focus']][$run['duo']];
            $cell ??= ['total' => 0, 'done' => 0, 'started' => 0, 'open' => 0, 'given_up' => 0];
            $cell['total']++;
            $cell[$run['state']]++;
            unset($cell);
        }

        ksort($grids);

        return $grids;
    }
}

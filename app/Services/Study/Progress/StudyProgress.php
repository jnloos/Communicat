<?php

namespace App\Services\Study\Progress;

use App\Discussion\Metrics\SpokenTurns;
use App\Discussion\Values\JobStatus;
use App\Jobs\RunStudyProject;
use App\Models\Expert;
use App\Models\JobLog;
use App\Models\Project;
use App\Models\TagCategory;
use App\Models\TagScope;
use App\Models\TagValue;
use App\Services\Study\Control\GiveUp;
use App\Services\Study\Control\QueuedRuns;
use App\Services\Tags\TagNames;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Thesis study, see docs/study.md.
 *
 * Where a study batch stands, for the progress page: how many runs are done,
 * how fast turns come in, whether the workers still move, what went wrong in the
 * last hour.
 *
 * A study cell is a project tagged with the `focus profile` category; its grid
 * position comes from that tag and `duo profile`, its batch from `wave`.
 */
class StudyProgress
{
    private const CURRENT_RUNS = 10;

    public function __construct(private readonly SpokenTurns $spokenTurns, private readonly GiveUp $giveUp) {}

    public function read(?int $waveId = null): array
    {
        $categories = $this->categories();

        $missing = array_keys(array_filter(['focus' => $categories['focus'], 'duo' => $categories['duo']], fn ($category) => $category === null));

        if ($missing !== []) {
            return ['missing' => array_map(fn (string $key) => config('study.tags')[$key], $missing)];
        }

        $tags = $this->tagsOfCells($categories);

        if ($waveId !== null) {
            $tags = $tags->filter(fn (array $cell) => ($cell['wave'] ?? null) === $waveId);
        }

        $projects = Project::whereKey($tags->keys()->all())->get(['id', 'pipeline', 'turn_budget']);
        $spoken = $this->spokenTurns->counts($projects);
        // The superseded tag, not failed_jobs: a job failed while being reserved leaves a row there for a run that goes on.
        $givenUp = array_fill_keys($this->giveUp->marked($projects->modelKeys()), true);

        $runs = $projects->map(fn (Project $project) => [
            'id' => $project->id,
            'pipeline' => $project->pipeline,
            'spoken' => $spoken[$project->id] ?? 0,
            'budget' => (int) $project->turn_budget,
            'focus' => $tags[$project->id]['focus'],
            'duo' => $tags[$project->id]['duo'] ?? null,
            'remaining' => max(0, (int) $project->turn_budget - ($spoken[$project->id] ?? 0)),
            'state' => $this->state($spoken[$project->id] ?? 0, (int) $project->turn_budget, isset($givenUp[$project->id])),
            // Only a cell placed by scenario and block can be told apart from its neighbours.
            'cell' => isset($tags[$project->id]['scenario'], $tags[$project->id]['block'])
                ? implode('|', [$project->pipeline, ...array_map(fn (string $key) => $tags[$project->id][$key] ?? '', ['wave', 'scenario', 'block', 'focus', 'duo'])])
                : null,
        ]);

        // A given-up run with a replacement (:a2/:a3, same cell tags) is no run of its cell any more.
        $replacedCells = $runs->where('state', '!=', 'given_up')->pluck('cell')->filter()->flip();
        $replaced = $runs->filter(fn (array $run) => $run['state'] === 'given_up' && $run['cell'] !== null && isset($replacedCells[$run['cell']]));
        $runs = $runs->diffKeys($replaced);

        $ids = $projects->modelKeys();
        $turnsLastHour = JobLog::whereIn('project_id', $ids)->whereNotNull('words')->where('finished_at', '>=', now()->subHour())->count();
        $lastTurnAt = JobLog::whereIn('project_id', $ids)->max('finished_at');
        $remaining = $runs->where('state', '!=', 'given_up')->sum('remaining');
        $silent = $remaining > 0 && ($lastTurnAt === null || now()->diffInMinutes($lastTurnAt, true) > config('study.stale_after_minutes'));

        return [
            'missing' => [],
            'waves' => $categories['wave']?->values->pluck('name', 'id')->all() ?? [],
            'rows' => $categories['focus']->values->pluck('name', 'id')->all(),
            'columns' => $categories['duo']->values->pluck('name', 'id')->all(),
            'grids' => $this->grids($runs),
            'shares' => $this->shares($projects->whereIn('id', $runs->where('state', 'done')->pluck('id')), $runs, $categories),
            'totals' => array_merge(['total' => $runs->count(), 'done' => 0, 'started' => 0, 'open' => 0, 'given_up' => 0], $runs->countBy('state')->all()),
            'turnsPerHour' => $turnsLastHour,
            'hoursLeft' => $turnsLastHour > 0 ? $remaining / $turnsLastHour : null,
            'lastTurnAt' => $lastTurnAt,
            'remaining' => $remaining,
            // Parked runs wait by design: a standstill needs at least one open run that is not parked.
            'stale' => $silent && ! $this->allParked($runs->where('state', '!=', 'given_up')->where('remaining', '>', 0)->pluck('id')),
            'current' => $this->current($runs->where('state', 'started')),
            'tokens' => $this->tokens($ids),
            'disruptions' => $this->disruptions($ids),
            'queued' => count(app(QueuedRuns::class)->ids()),
            'failedJobs' => DB::table('failed_jobs')->where('queue', RunStudyProject::CONNECTION)->latest('failed_at')->limit(20)->get(['payload', 'exception', 'failed_at'])
                ->map(fn ($row) => ['project' => QueuedRuns::projectIdIn($row->payload), 'reason' => strtok($row->exception, "\n"), 'at' => $row->failed_at])
                ->all(),
        ];
    }

    /** @param  Collection<int, int>  $openIds */
    private function allParked(Collection $openIds): bool
    {
        if ($openIds->isEmpty()) {
            return false;
        }

        $parked = app(QueuedRuns::class)->parked();

        return $openIds->every(fn (int $id) => isset($parked[$id]));
    }

    /**
     * The started runs by latest job_log, at most CURRENT_RUNS: what the workers touched last.
     *
     * @return list<array{id: int, pipeline: string, spoken: int, budget: int}>
     */
    private function current(Collection $started): array
    {
        $byId = $started->keyBy('id');

        return JobLog::whereIn('project_id', $byId->keys())->groupBy('project_id')
            ->selectRaw('project_id, max(id) as last_id')->orderByDesc('last_id')->limit(self::CURRENT_RUNS)
            ->pluck('project_id')
            ->map(fn (int $id) => array_intersect_key($byId[$id], array_flip(['id', 'pipeline', 'spoken', 'budget'])))
            ->all();
    }

    /**
     * Input and output tokens over the runs' prompt logs, and the cost at study.cost's price per
     * million tokens (null without one, partial when a model has none).
     *
     * @return array{in: int, out: int, cost: ?float, costPartial: bool}
     */
    private function tokens(array $projectIds): array
    {
        // The page polls every 30 s and this sums every prompt log of the wave: a minute old is fresh enough.
        $rows = collect(Cache::remember('study.tokens.'.md5(implode(',', $projectIds)), 60, fn () => DB::table('prompt_logs')
            ->join('job_logs', 'job_logs.id', '=', 'prompt_logs.job_log_id')
            ->whereIn('job_logs.project_id', $projectIds)->groupBy('prompt_logs.model')
            ->selectRaw('prompt_logs.model as model, sum(prompt_logs.tokens_in) as tokens_in, sum(prompt_logs.tokens_out) as tokens_out')
            ->get()->map(fn (object $row) => (array) $row)->all()));

        $prices = config('study.cost') ?: [];
        $cost = null;
        $partial = false;

        foreach ($rows as $row) {
            $price = $prices[$row['model']] ?? null;

            // A malformed entry counts as no price rather than breaking the page and study:watch.
            if (! is_numeric($price['input'] ?? null) || ! is_numeric($price['output'] ?? null)) {
                $partial = $prices !== [];
            } else {
                $cost += ($row['tokens_in'] * $price['input'] + $row['tokens_out'] * $price['output']) / 1_000_000;
            }
        }

        return ['in' => (int) $rows->sum('tokens_in'), 'out' => (int) $rows->sum('tokens_out'), 'cost' => $cost, 'costPartial' => $partial];
    }

    /** @return array<string, TagCategory|null> config key => category, matched by name like everywhere else */
    /**
     * The focus persona's turn share (percent) per pipeline, profile (focus, duo) and attribute (S, G, E) at + and −,
     * over the finished runs: a live view of what analysis/confirmatory.py tests, but averaged over runs, without
     * pairing by scenario and without a test.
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
            ->filter(fn (TagCategory $category) => TagNames::same($category->name, config('study.persona_tags.focus')))->modelKeys();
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

    private function categories(): array
    {
        $all = TagCategory::ofScope(TagScope::Project)
            ->with(['values' => fn ($query) => $query->orderBy('position')->orderBy('id')])
            ->get();

        return array_map(
            fn (string $name) => $all->first(fn (TagCategory $category) => TagNames::same($category->name, $name)),
            config('study.tags'),
        );
    }

    /** @return Collection<int, array<string, int>> project id => [config key => tag value id], cells only */
    private function tagsOfCells(array $categories): Collection
    {
        $keyOf = collect($categories)->filter()->mapWithKeys(fn (TagCategory $category, string $key) => [$category->id => $key]);

        return DB::table('taggables')
            ->where('taggable_type', (new Project)->getMorphClass())
            ->whereIn('tag_category_id', $keyOf->keys())
            ->get(['taggable_id', 'tag_category_id', 'tag_value_id'])
            ->groupBy('taggable_id')
            ->map(fn (Collection $rows) => $rows->mapWithKeys(fn ($row) => [$keyOf[$row->tag_category_id] => (int) $row->tag_value_id])->all())
            ->filter(fn (array $cell) => isset($cell['focus']));
    }

    private function state(int $spoken, int $budget, bool $givenUp): string
    {
        return match (true) {
            $spoken >= $budget => 'done',
            $givenUp => 'given_up',
            $spoken > 0 => 'started',
            default => 'open',
        };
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

    /** "interrupted · RateLimitedException" => count, over the last hour; the class only, never the message */
    private function disruptions(array $projectIds): array
    {
        return JobLog::whereIn('project_id', $projectIds)
            ->whereIn('status', [JobStatus::Failed, JobStatus::Interrupted])
            ->where('finished_at', '>=', now()->subHour())
            ->get(['status', 'error'])
            ->countBy(fn (JobLog $log) => $log->status->value.' · '.ErrorClass::of($log->error))
            ->sortDesc()
            ->all();
    }
}

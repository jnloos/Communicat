<?php

namespace App\Services\Study\Studies\Main;

use App\Services\Study\Studies\MainStudy;
use Illuminate\Support\Collection;

/**
 * Thesis study, see docs/study.md.
 *
 * What the plan preview adds for the main study: how the focus seat and the focus subgroup fall, how often each
 * first name is used, whether a full name comes back within an instance, and which persona's prompt to show.
 */
final class MainPlanReport
{
    public function __construct(private readonly MainStudy $study) {}

    /**
     * @param  list<MainRun>  $runs
     * @return array{tables: list<array{title: string, columns: list<string>, rows: list<list<int|float|string>>}>, notes: list<string>}
     */
    public function describe(array $runs): array
    {
        if ($runs === []) {
            return ['tables' => [], 'notes' => []];
        }

        $plans = collect($runs);
        $seats = $this->seats($plans);
        $subgroups = $this->subgroups($plans);
        $names = $this->names($plans);
        $perPipeline = fn (array $byPipeline) => collect($byPipeline)->map(fn (array $counts, string $pipeline) => [$pipeline, ...array_values($counts)])->values()->all();
        $profiles = collect($subgroups)->flatMap(fn (array $counts) => array_keys($counts))->unique()->sort()->values()->all();

        return [
            'tables' => [
                ['title' => __('study.main.plan.seats'), 'columns' => ['', ...array_map(fn (int $seat) => __('study.main.plan.seat', ['seat' => $seat]), [1, 2, 3])],
                    'rows' => [
                        ...$perPipeline($seats['per_pipeline']),
                        [__('study.plan.all'), ...array_values($seats['total'])],
                        [__('study.main.plan.per_cell'), ...array_map(fn (array $range) => "{$range['min']}–{$range['max']}", array_values($seats['per_cell']))],
                    ]],
                ['title' => __('study.main.plan.subgroups'), 'columns' => ['', ...$profiles],
                    'rows' => collect($subgroups)->map(fn (array $counts, string $subgroup) => [$subgroup, ...array_map(fn ($profile) => $counts[$profile] ?? 0, $profiles)])->values()->all()],
                ['title' => __('study.main.plan.names'), 'columns' => [__('study.main.plan.pool'), 'Min', 'Median', 'Max'],
                    'rows' => collect($names)->map(fn (array $counts, string $pool) => [$pool, ...array_values($counts)])->values()->all()],
            ],
            'notes' => [__('study.main.plan.duplicates', ['count' => $this->duplicateFullNames($plans)])],
        ];
    }

    /**
     * Per scenario the focus persona of block 1, hh, first pipeline: what it reads about itself, the others and the
     * topic.
     *
     * @param  list<MainRun>  $runs
     * @return array<string, array{0: MainRun, 1: string}> batch => [run, persona uuid]
     */
    public function promptSamples(array $runs): array
    {
        $samples = [];

        foreach (collect($runs)->where('block', 1)->groupBy(fn (MainRun $run) => $run->batch()) as $batch => $instance) {
            $run = $instance->first(fn (MainRun $run) => $run->focusStatus.$run->duoStatus === 'hh');
            $samples[$batch] = [$run, $run->personas['focus']->uuid];
        }

        return $samples;
    }

    /**
     * Focus seat counts overall and per pipeline, and per seat the fewest and most
     * times it falls to the focus within one cell (focus × duo profile). Seats are
     * drawn per run and never balanced; this only makes a skew visible.
     */
    private function seats(Collection $plans): array
    {
        $count = fn (Collection $runs) => array_replace([1 => 0, 2 => 0, 3 => 0], $runs->countBy(fn (MainRun $run) => $run->seatOf('focus'))->all());
        $cells = $plans->groupBy(fn (MainRun $run) => $run->focusProfile().'/'.$run->duoProfile())->map($count);

        return [
            'total' => $count($plans),
            'per_pipeline' => $plans->groupBy('pipeline')->map($count)->all(),
            'per_cell' => collect([1, 2, 3])->mapWithKeys(fn (int $seat) => [$seat => [
                'min' => $cells->min(fn (array $seats) => $seats[$seat]) ?? 0,
                'max' => $cells->max(fn (array $seats) => $seats[$seat]) ?? 0,
            ]])->all(),
        ];
    }

    /** @return array<string, array<string, int>> focus subgroup => focus profile => runs */
    private function subgroups(Collection $plans): array
    {
        return $plans->groupBy(fn (MainRun $run) => $run->personas['focus']->subgroup)
            ->map(fn (Collection $runs) => $runs->countBy(fn (MainRun $run) => $run->focusProfile())->sortKeys()->all())
            ->sortKeys()
            ->all();
    }

    /**
     * Personas per first-name id, summarised per gender × subgroup; names never
     * drawn count as 0, so a pool used unevenly shows.
     *
     * @return array<string, array{min: int, median: float, max: int}> "G+ DE" => …
     */
    private function names(Collection $plans): array
    {
        $personas = $plans->flatMap(fn (MainRun $run) => array_values($run->personas))->unique('uuid');
        $used = $personas->countBy(fn (MainPersona $persona) => $persona->firstNameId);

        return collect($this->study->namePools())->map(function (array $ids) use ($used) {
            $counts = collect($ids)->map(fn (string $id) => $used[$id] ?? 0);

            return ['min' => $counts->min(), 'median' => $counts->median(), 'max' => $counts->max()];
        })->all();
    }

    /** Full names that appear in more than one instance; the planner promises 0. */
    private function duplicateFullNames(Collection $plans): int
    {
        return $plans->flatMap(fn (MainRun $run) => array_map(fn (MainPersona $persona) => [$persona->name, "{$run->scenario}:{$run->block}"], array_values($run->personas)))
            ->unique(fn (array $pair) => implode('|', $pair))
            ->countBy(fn (array $pair) => $pair[0])
            ->filter(fn (int $instances) => $instances > 1)
            ->count();
    }
}

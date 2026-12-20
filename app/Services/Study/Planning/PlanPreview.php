<?php

namespace App\Services\Study\Planning;

use App\Discussion\Support\PromptRenderer;
use App\Models\Expert;
use App\Models\Project;
use App\Models\User;
use App\Services\Study\Studies\DescribesPlan;
use App\Services\Study\Studies\Persona;
use App\Services\Study\Studies\Run;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Thesis study, see docs/study.md.
 *
 * What study:plan would write, before it does (spec 4): runs and personas new or
 * present, whatever the study adds (DescribesPlan: for the main study how the focus seat and the
 * focus subgroup fall and how often each first name is used), and the real prompt of one persona per
 * batch. No costs.
 */
final class PlanPreview
{
    private const UUID_CHUNK = 1000;

    public function __construct(
        private readonly Catalog $catalog,
        private readonly PlanWriter $writer,
        private readonly PromptRenderer $prompts,
    ) {}

    /** @return array{problems: list<string>, runs: array, personas: array, tables: list<array>, notes: list<string>, prompts: array<string, string>} */
    public function of(PreparedPlan $plan, User $owner, bool $withPrompts = true): array
    {
        $plans = collect($plan->plans);
        $personas = $plans->flatMap(fn (Run $run) => $run->seating())->unique(fn (Persona $persona) => $persona->uuid())->values();
        $described = $plan->study instanceof DescribesPlan ? $plan->study->describe($plan->plans) : ['tables' => [], 'notes' => []];

        return [
            'problems' => $plan->problems,
            'runs' => $this->runs($plans),
            'personas' => $this->present($personas->map(fn (Persona $persona) => $persona->uuid())->all(), Expert::class),
            'tables' => $described['tables'],
            'notes' => $described['notes'],
            'prompts' => $withPrompts && $plan->isAcceptable() ? $this->prompts($plan, $owner) : [],
        ];
    }

    /**
     * The preview's numbers as titled tables, the one layout study:plan and the
     * planning page both show.
     *
     * @return list<array{title: string, columns: list<string>, rows: list<list<int|float|string>>}>
     */
    public static function tables(array $preview): array
    {
        if ($preview['runs']['total'] === 0) {
            return [];
        }

        $perPipeline = fn (array $byPipeline) => collect($byPipeline)->map(fn (array $counts, string $pipeline) => [$pipeline, ...array_values($counts)])->values()->all();
        $all = __('study.plan.all');

        return [
            ['title' => __('study.plan.runs'), 'columns' => [__('study.plan.pipeline'), __('study.plan.total'), __('study.plan.new'), __('study.plan.existing')],
                'rows' => [...$perPipeline($preview['runs']['per_pipeline']), [$all, $preview['runs']['total'], $preview['runs']['new'], $preview['runs']['existing']]]],
            ['title' => __('study.plan.personas'), 'columns' => [__('study.plan.total'), __('study.plan.new'), __('study.plan.existing')],
                'rows' => [array_values($preview['personas'])]],
            ...($preview['tables'] ?? []),
        ];
    }

    /** @return array{total: int, new: int, existing: int, per_pipeline: array<string, array{total: int, new: int, existing: int}>} */
    private function runs(Collection $plans): array
    {
        $existing = array_flip($this->existing($plans->map(fn (Run $run) => $run->uuid())->all(), Project::class));
        $count = fn (Collection $runs) => [
            'total' => $runs->count(),
            'new' => $runs->reject(fn (Run $run) => isset($existing[$run->uuid()]))->count(),
            'existing' => $runs->filter(fn (Run $run) => isset($existing[$run->uuid()]))->count(),
        ];

        return $count($plans) + ['per_pipeline' => $plans->groupBy(fn (Run $run) => $run->projectAttributes()['pipeline'])->map($count)->all()];
    }

    /** @return array{total: int, new: int, existing: int} */
    private function present(array $uuids, string $model): array
    {
        $existing = count($this->existing($uuids, $model));

        return ['total' => count($uuids), 'new' => count($uuids) - $existing, 'existing' => $existing];
    }

    /** @return list<string> the uuids that exist already */
    private function existing(array $uuids, string $model): array
    {
        return collect(array_chunk($uuids, self::UUID_CHUNK))
            ->flatMap(fn (array $chunk) => $model::whereIn('uuid', $chunk)->pluck('uuid'))
            ->all();
    }

    /**
     * Per batch, what one persona reads about itself, the others and the topic: the sample the study names
     * (DescribesPlan::promptSamples()), else the first seated persona of the batch's first run. Rendered from a
     * real project: the unit of the sample run is written in a transaction and rolled back, like the bundle
     * preview, so the text is the real one and no persona gets locked.
     *
     * @return array<string, string> batch => prompt text
     */
    private function prompts(PreparedPlan $plan, User $owner): array
    {
        $texts = [];

        foreach ($this->samples($plan) as $batch => [$run, $personaUuid]) {
            $unit = array_values(array_filter($plan->plans, fn (Run $other) => $other->batch() === $batch && $other->unit() === $run->unit()));

            DB::beginTransaction();
            try {
                $catalog = $this->catalog->ensure($plan->study, $unit);
                $this->writer->writeInstance($unit, $catalog, $owner);
                $texts[$batch] = $this->render(Project::where('uuid', $run->uuid())->firstOrFail(), $personaUuid);
            } finally {
                DB::rollBack();
            }
        }

        return $texts;
    }

    /** @return array<string, array{0: Run, 1: string}> batch => [run, persona uuid] */
    private function samples(PreparedPlan $plan): array
    {
        if ($plan->study instanceof DescribesPlan) {
            return $plan->study->promptSamples($plan->plans);
        }

        $samples = [];
        foreach ($plan->plans as $run) {
            $samples[$run->batch()] ??= [$run, $run->seating()[0]->uuid()];
        }

        return $samples;
    }

    /** The persona, participants and project partials with the variables ThinkAsSpeaker passes. */
    private function render(Project $project, string $focusUuid): string
    {
        $expert = $project->contributingExperts()->firstWhere('uuid', $focusUuid);

        return implode("\n\n", [
            $this->prompts->render('prompts.partials.persona', ['expert' => $expert, 'project' => $project]),
            $this->prompts->render('prompts.partials.participants', ['project' => $project] + $this->prompts->participants($project)),
            $this->prompts->render('prompts.partials.project', ['project' => $project]),
        ]);
    }
}

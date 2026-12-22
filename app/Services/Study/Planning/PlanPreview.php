<?php

namespace App\Services\Study\Planning;

use App\Discussion\Support\PromptRenderer;
use App\Models\Project;
use App\Models\StudyPersona;
use App\Models\StudyRun;
use App\Models\User;
use App\Services\Study\Studies\DescribesPlan;
use App\Services\Study\Studies\Persona;
use App\Services\Study\Studies\Run;
use App\Services\Study\Studies\Study;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * What study:plan would write: new and existing runs, and for the new ones their personas, the study's own tables
 * (DescribesPlan) and one real prompt per batch. A dry run shows its own draw, not the one a later apply stores.
 */
final class PlanPreview
{
    public function __construct(
        private readonly Catalog $catalog,
        private readonly PlanWriter $writer,
        private readonly PromptRenderer $prompts,
    ) {}

    /** @return array{problems: list<string>, runs: array, personas: int, tables: list<array>, notes: list<string>, prompts: array<string, string>} */
    public function of(PreparedPlan $plan, User $owner, bool $withPrompts = true): array
    {
        $unwritten = $this->writer->unwritten($plan->plans);
        $described = $unwritten !== [] && $plan->study instanceof DescribesPlan ? $plan->study->describe($unwritten) : ['tables' => [], 'notes' => []];

        return [
            'problems' => $plan->problems,
            'runs' => $this->runs($plan->plans, $unwritten),
            'personas' => collect($unwritten)->flatMap(fn (Run $run) => $run->seating())->unique(fn (Persona $persona) => $persona->uuid())->count(),
            'tables' => $described['tables'],
            'notes' => $described['notes'],
            'prompts' => $withPrompts && $plan->isAcceptable() ? $this->prompts($plan->study, $unwritten, $owner) : [],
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
            ['title' => __('study.plan.personas'), 'columns' => [__('study.plan.new')], 'rows' => [[$preview['personas']]]],
            ...($preview['tables'] ?? []),
        ];
    }

    /**
     * @param  list<Run>  $plans
     * @param  list<Run>  $unwritten
     * @return array{total: int, new: int, existing: int, per_pipeline: array<string, array{total: int, new: int, existing: int}>}
     */
    private function runs(array $plans, array $unwritten): array
    {
        $new = array_flip(array_map(fn (Run $run) => $run->uuid(), $unwritten));
        $count = fn (Collection $runs) => [
            'total' => $runs->count(),
            'new' => $runs->filter(fn (Run $run) => isset($new[$run->uuid()]))->count(),
            'existing' => $runs->reject(fn (Run $run) => isset($new[$run->uuid()]))->count(),
        ];

        return $count(collect($plans)) + ['per_pipeline' => collect($plans)->groupBy(fn (Run $run) => $run->projectAttributes()['pipeline'])->map($count)->all()];
    }

    /**
     * One sample prompt per batch, rendered from a real project written in a rolled-back transaction, so no persona
     * gets locked.
     *
     * @param  list<Run>  $plans
     * @return array<string, string> batch => prompt text
     */
    private function prompts(Study $study, array $plans, User $owner): array
    {
        $texts = [];

        foreach ($this->samples($study, $plans) as $batch => [$run, $personaUuid]) {
            $unit = array_values(array_filter($plans, fn (Run $other) => $other->batch() === $batch && $other->unit() === $run->unit()));

            DB::beginTransaction();
            try {
                $catalog = $this->catalog->ensure($unit);
                $this->writer->open($unit, $catalog, $owner);
                $texts[$batch] = $this->render(Project::findOrFail(StudyRun::where('uuid', $run->uuid())->value('project_id')), $personaUuid);
            } finally {
                DB::rollBack();
            }
        }

        return $texts;
    }

    /**
     * @param  list<Run>  $plans
     * @return array<string, array{0: Run, 1: string}> batch => [run, persona uuid]
     */
    private function samples(Study $study, array $plans): array
    {
        if ($study instanceof DescribesPlan) {
            return $study->promptSamples($plans);
        }

        $samples = [];
        foreach ($plans as $run) {
            $samples[$run->batch()] ??= [$run, $run->seating()[0]->uuid()];
        }

        return $samples;
    }

    /** The persona, participants and project partials with the variables ThinkAsSpeaker passes. */
    private function render(Project $project, string $personaUuid): string
    {
        $expert = $project->contributingExperts()->firstWhere('id', StudyPersona::where('uuid', $personaUuid)->value('expert_id'));

        return implode("\n\n", [
            $this->prompts->render('prompts.partials.persona', ['expert' => $expert, 'project' => $project]),
            $this->prompts->render('prompts.partials.participants', ['project' => $project] + $this->prompts->participants($project)),
            $this->prompts->render('prompts.partials.project', ['project' => $project]),
        ]);
    }
}

<?php

namespace App\Services\Study\Export;

use App\Discussion\Support\PersonaLines;
use App\Discussion\Values\JobStatus;
use App\Discussion\Values\ShareReport;
use App\Models\JobLog;
use App\Models\PersonaAttribute;
use App\Models\Project;
use App\Models\TagCategory;
use Illuminate\Support\Collection;

/** runs.csv: one row per run, one column per project tag category. */
final class RunTable
{
    /** The columns before the project tag columns, and those after them. */
    private const HEAD = ['run_uuid', 'run_id', 'title', 'description', 'pipeline', 'model', 'seed', 'turn_budget'];

    private const TAIL = ['attribute_visibility', 'turns_spoken', 'turns_failed_without_speaking', 'turns_interrupted', 'code_commit'];

    private readonly TagColumns $tags;

    /**
     * @param  Collection<int, TagCategory>  $categories  the project tag categories, in column order
     * @param  Collection<int, PersonaAttribute>  $definitions  every attribute definition, read once for all runs
     * @param  ExportIds  $ids  the study's uuids, read once for all runs
     */
    public function __construct(Collection $categories, private readonly Collection $definitions, private readonly ExportIds $ids)
    {
        $this->tags = new TagColumns($categories, [...self::HEAD, ...self::TAIL]);
    }

    /** @return list<string> */
    public function columns(): array
    {
        return [...self::HEAD, ...$this->tags->headers(), ...self::TAIL];
    }

    /**
     * @param  Collection<int, Project>  $runs  with tagValues and attributeVisibilityRows loaded
     * @param  Collection<int, ShareReport>  $reports  by project id
     * @return list<array<string, scalar|null>>
     */
    public function rows(Collection $runs, Collection $reports): array
    {
        $interrupted = JobLog::whereIn('project_id', $runs->pluck('id'))
            ->where('status', JobStatus::Interrupted)
            ->groupBy('project_id')
            ->selectRaw('project_id, count(*) as n')
            ->pluck('n', 'project_id');

        return $runs->map(function (Project $run) use ($reports, $interrupted) {
            $report = $reports[$run->id];

            return [
                'run_uuid' => $this->ids->run($run->id),
                'run_id' => $run->id,
                'title' => $run->title,
                'description' => $run->description,
                'pipeline' => $run->pipeline,
                'model' => $run->model,
                'seed' => $run->seed,
                'turn_budget' => $run->turn_budget,
            ] + $this->tags->cells($run->tagValues) + [
                'attribute_visibility' => $this->visibilityCell($run),
                'turns_spoken' => $report->spokenTurns,
                'turns_failed_without_speaking' => $report->failedTurns,
                'turns_interrupted' => (int) ($interrupted[$run->id] ?? 0),
                // Runs frozen without provenance stay empty, never guessed.
                'code_commit' => $run->run_config['provenance']['commit'] ?? null,
            ];
        })->values()->all();
    }

    /** `Role=all; gender=own` in the order of the definitions; empty when none is defined. */
    private function visibilityCell(Project $run): string
    {
        return collect(PersonaLines::visibilitiesOf($run, $this->definitions))
            ->map(fn ($level, $name) => "{$name}={$level->value}")
            ->implode('; ');
    }
}

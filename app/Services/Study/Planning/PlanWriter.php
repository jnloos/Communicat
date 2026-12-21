<?php

namespace App\Services\Study\Planning;

use App\Actions\Projects\OpenProject;
use App\Models\Expert;
use App\Models\ProjectGroup;
use App\Models\StudyPersona;
use App\Models\StudyRun;
use App\Models\User;
use App\Services\Study\Studies\Persona;
use App\Services\Study\Studies\Run;
use App\Services\Study\Studies\Study;
use Illuminate\Support\Facades\DB;

/**
 * Opens planned runs as projects and experts, idempotent by content-derived uuid. One transaction per unit, so an
 * abort leaves whole units only.
 */
final class PlanWriter
{
    /** Names per whereIn query of the foreign-name check. */
    private const NAME_CHUNK = 1000;

    public function __construct(
        private readonly Catalog $catalog,
        private readonly OpenProject $openProject,
    ) {}

    /**
     * Why writing these plans would not give what the study describes.
     *
     * @param  list<Run>  $plans
     * @return list<string>
     */
    public function problems(Study $study, array $plans): array
    {
        return [...$this->catalog->problems($plans), ...$this->foreignNames($study, $plans)];
    }

    /**
     * @param  list<Run>  $plans
     * @param  (callable(string $batch): void)|null  $progress  called after each batch
     *
     * @throws PlanRefused
     */
    public function write(Study $study, array $plans, User $owner, ?callable $progress = null): void
    {
        $problems = $this->problems($study, $plans);
        if ($problems !== []) {
            throw new PlanRefused($problems);
        }

        $catalog = DB::transaction(fn () => $this->catalog->ensure($plans));

        foreach (collect($plans)->groupBy(fn (Run $run) => $run->batch()) as $batch => $runs) {
            foreach ($runs->groupBy(fn (Run $run) => $run->unit()) as $instance) {
                DB::transaction(fn () => $this->writeInstance($instance->all(), $catalog, $owner));
            }

            if ($progress !== null) {
                $progress((string) $batch);
            }
        }
    }

    /**
     * The runs of one unit of a batch (Run::unit()) and their personas.
     * Each run goes into the owner's sidebar group (Run::group()). Public for the
     * preview, which writes one instance and rolls it back.
     *
     * @param  list<Run>  $runs
     */
    public function writeInstance(array $runs, CatalogIds $catalog, User $owner): void
    {
        $existing = StudyRun::whereIn('uuid', array_map(fn (Run $run) => $run->uuid(), $runs))->pluck('uuid')->flip();
        $experts = [];

        foreach ($runs as $run) {
            $seated = array_map(fn (Persona $persona) => $experts[$persona->uuid()] ??= $this->persona($persona, $catalog), $run->seating());

            if ($existing->has($run->uuid())) {
                continue;
            }

            $project = $this->openProject->handle($owner, $run->projectAttributes(), $seated, $catalog->projectTags($run), $catalog->visibilities);
            StudyRun::create(['project_id' => $project->id, 'uuid' => $run->uuid()]);
            $project->fileInGroupFor($owner, ProjectGroup::firstOrCreate(['user_id' => $owner->id, 'name' => $run->group()])->id);
        }
    }

    /** @throws PlanRefused when the persona exists but no longer says what its uuid promises */
    private function persona(Persona $plan, CatalogIds $catalog): Expert
    {
        $expertId = StudyPersona::where('uuid', $plan->uuid())->value('expert_id');
        $expert = $expertId === null ? null : Expert::find($expertId);

        if ($expert === null) {
            $expert = Expert::create(['name' => $plan->name(), 'description' => $plan->description()]);
            StudyPersona::create(['expert_id' => $expert->id, 'uuid' => $plan->uuid()]);
            $expert->syncAttributeValues($catalog->attributeValues($plan));
            $expert->syncTags($catalog->personaTags($plan));

            return $expert;
        }

        $actual = [$expert->name, $expert->description, $expert->personaAttributes->pluck('pivot.value', 'id')->only(array_keys($catalog->attributeValues($plan)))->all()];
        $wanted = [$plan->name(), $plan->description(), $catalog->attributeValues($plan)];
        ksort($actual[2]);
        ksort($wanted[2]);

        if ($actual !== $wanted) {
            throw new PlanRefused(["Persona {$plan->uuid()} ({$expert->name}) was changed by hand: name, description or attributes differ from its plan."]);
        }

        // Tags reach no prompt and stay writable on a persona already in a run; add what is missing, change nothing.
        $missing = array_diff_key($catalog->personaTags($plan), $expert->tagSelection());
        if ($missing !== []) {
            $expert->syncTags($missing);
        }

        return $expert;
    }

    /**
     * Planned full names already held by a persona outside this study's plan up to the last planned batch. Two people
     * of one name could not be told apart in the data.
     *
     * @param  list<Run>  $plans
     * @return list<string>
     */
    private function foreignNames(Study $study, array $plans): array
    {
        $batches = $study->batches();
        $last = max([-1, ...array_map(fn (Run $run) => (int) array_search($run->batch(), $batches, true), $plans)]);
        $own = $last < 0 ? [] : BatchPlans::upTo($study, $batches[$last]);

        $planned = [];
        foreach ($plans as $run) {
            foreach ($run->seating() as $persona) {
                $planned[$persona->name()] = [];
            }
        }
        foreach ($own as $run) {
            foreach ($run->seating() as $persona) {
                if (isset($planned[$persona->name()])) {
                    $planned[$persona->name()][$persona->uuid()] = true;
                }
            }
        }

        $problems = [];
        foreach (array_chunk(array_keys($planned), self::NAME_CHUNK) as $names) {
            $experts = Expert::whereIn('name', $names)->get(['id', 'name']);
            $uuids = StudyPersona::whereIn('expert_id', $experts->modelKeys())->pluck('uuid', 'expert_id');
            foreach ($experts as $expert) {
                if (! isset($planned[$expert->name][$uuids[$expert->id] ?? ''])) {
                    $problems[] = "{$expert->name} already exists as expert {$expert->id}, which is not this study's persona.";
                }
            }
        }

        return $problems;
    }
}

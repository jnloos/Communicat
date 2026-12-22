<?php

namespace App\Services\Study\Planning;

use App\Actions\Projects\OpenProject;
use App\Models\Expert;
use App\Models\ProjectGroup;
use App\Models\StudyPersona;
use App\Models\StudyRun;
use App\Models\TagValue;
use App\Models\User;
use App\Services\Study\Studies\Persona;
use App\Services\Study\Studies\Run;
use App\Services\Study\Studies\Study;
use App\Services\Study\StudyRuns;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Opens planned runs as projects and experts. A plan draws its cast anew on every call, so a batch is written whole, in
 * one transaction, and never again: from then on the database holds who sits where.
 */
final class PlanWriter
{
    /** Values per whereIn query. */
    private const CHUNK = 1000;

    public function __construct(
        private readonly Catalog $catalog,
        private readonly OpenProject $openProject,
    ) {}

    /**
     * Why writing these plans would not give what the study describes.
     *
     * @param  list<Run>  $plans  whole batches
     * @return list<string>
     */
    public function problems(Study $study, array $plans): array
    {
        $unwritten = $this->unwritten($plans);

        return [...$this->partlyWritten($plans, $unwritten), ...$this->catalog->problems($unwritten), ...$this->foreignNames($study, $unwritten)];
    }

    /**
     * @param  list<Run>  $plans
     * @return list<Run> those with no project yet
     */
    public function unwritten(array $plans): array
    {
        $written = [];
        foreach (array_chunk(array_map(fn (Run $run) => $run->uuid(), $plans), self::CHUNK) as $uuids) {
            $written += StudyRun::whereIn('uuid', $uuids)->pluck('id', 'uuid')->all();
        }

        return array_values(array_filter($plans, fn (Run $run) => ! isset($written[$run->uuid()])));
    }

    /**
     * Writes the batches that are not written yet.
     *
     * @param  list<Run>  $plans  whole batches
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

        $unwritten = $this->unwritten($plans);
        $catalog = DB::transaction(fn () => $this->catalog->ensure($unwritten));

        foreach (collect($unwritten)->groupBy(fn (Run $run) => $run->batch()) as $batch => $runs) {
            DB::transaction(fn () => $this->open($runs->all(), $catalog, $owner));

            if ($progress !== null) {
                $progress((string) $batch);
            }
        }
    }

    /**
     * Opens the runs and their personas, each run in the owner's sidebar group (Run::group()). Public for the preview,
     * which writes one unit and rolls it back.
     *
     * @param  list<Run>  $runs
     */
    public function open(array $runs, CatalogIds $catalog, User $owner): void
    {
        $experts = [];

        foreach ($runs as $run) {
            $seated = [];
            foreach ($run->seating() as $persona) {
                $seated[] = $experts[$persona->uuid()] ??= $this->persona($persona, $catalog);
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

        return $expert;
    }

    /**
     * A batch with some of its runs missing cannot be completed: a new draw would give them another cast.
     *
     * @param  list<Run>  $plans
     * @param  list<Run>  $unwritten
     * @return list<string>
     */
    private function partlyWritten(array $plans, array $unwritten): array
    {
        $planned = collect($plans)->countBy(fn (Run $run) => $run->batch());

        return collect($unwritten)
            ->countBy(fn (Run $run) => $run->batch())
            ->filter(fn (int $missing, string $batch) => $missing < $planned[$batch])
            ->map(fn (int $missing, string $batch) => "Batch {$batch}: {$missing} of {$planned[$batch]} runs are missing; a new draw would seat other people. Delete the rest of the batch to plan it anew.")
            ->values()
            ->all();
    }

    /**
     * Planned full names already held by an expert without this study's tag. Two people of one name could not be told
     * apart in the data.
     *
     * @param  list<Run>  $plans
     * @return list<string>
     */
    private function foreignNames(Study $study, array $plans): array
    {
        $names = collect($plans)->flatMap(fn (Run $run) => array_map(fn (Persona $persona) => $persona->name(), $run->seating()))->unique();

        return $names->chunk(self::CHUNK)
            ->flatMap(fn (Collection $chunk) => Expert::whereIn('name', $chunk)->with('tagValues.category')->get())
            ->reject(fn (Expert $expert) => $expert->tagValues->contains(fn (TagValue $value) => StudyRuns::isCategory($value->category->name, 'study') && $value->name === $study->name()))
            ->map(fn (Expert $expert) => "{$expert->name} already exists as expert {$expert->id}, which is not this study's persona.")
            ->values()
            ->all();
    }
}

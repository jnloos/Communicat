<?php

namespace App\Services\Study\Control;

use App\Jobs\RunStudyProject;
use App\Models\Project;
use App\Models\StudyEvent;
use App\Models\User;
use App\Services\Study\Planning\Catalog;
use App\Services\Study\Planning\ManifestFolder;
use App\Services\Study\Planning\Planner;
use App\Services\Study\Planning\RunPlan;
use App\Services\Study\Planning\PlanWriter;
use App\Services\Tags\TagNames;
use Illuminate\Support\Facades\DB;

/**
 * Thesis study, see docs/study.md.
 *
 * An emergency tool, shared by `study:replace` and the dashboard: a run that cannot get through is
 * written again from its own plan, identical in personas, seats, seed, topic, model, budget and
 * pipeline, under the key `...:a2`, `...:a3` and so on up to `:a9`. The old run stays given up and in the export.
 * The paper treats a replacement as a noted deviation; continuing is the normal way back.
 *
 * The plan is recomputed, not stored: the Planner is a pure function of the manifest (no database,
 * no global RNG). It reads the study's manifest folder as it is NOW: a manifest changed since the
 * run was planned gives another replacement, or none (not_in_plan). Keep a running study's files unchanged.
 */
final class ReplaceRun
{
    /** The highest replacement attempt (:a2 to :a9). */
    public const MAX_ATTEMPT = 9;

    public function __construct(
        private readonly GiveUp $giveUp,
        private readonly PlanWriter $writer,
        private readonly Catalog $catalog,
    ) {}

    /**
     * @throws ControlRefused
     */
    public function replace(Project $project): Replacement
    {
        if (! $this->giveUp->isMarked($project)) {
            throw new ControlRefused("Run {$project->id} is not given up; study:continue or let it run. A replacement is only for a given-up run.", 'not_given_up', ['id' => $project->id]);
        }

        [$study, $scenario] = $this->tagsOf($project);

        if ($study === null || $scenario === null) {
            throw new ControlRefused("Run {$project->id} carries no study and scenario tag.", 'no_study', ['id' => $project->id]);
        }

        $manifest = ManifestFolder::ofStudy($study);

        if ($manifest === null) {
            throw new ControlRefused("No manifest folder under resources/study/manifests holds study {$study}.", 'no_manifest', ['study' => $study]);
        }

        $number = (int) ltrim($scenario, 'S');
        $plan = $number >= 1 && $number <= count($manifest->scenarios()) ? $this->planOf($project, (new Planner)->plan($manifest, $number, $number)) : null;

        if ($plan === null) {
            throw new ControlRefused("Run {$project->id} is not in the plan of study {$study}'s manifest; its uuid matches no planned run.", 'not_in_plan', ['id' => $project->id, 'study' => $study]);
        }

        $attempt = $this->nextAttempt($plan);
        $replacement = $plan->attempt($attempt);
        $problems = $this->writer->problems($manifest, [$replacement]);

        if ($problems !== []) {
            throw new ControlRefused(implode("\n", $problems), 'plan_problems', ['problems' => implode(' ', $problems)]);
        }

        $owner = User::findOrFail($project->user_id);
        $ids = DB::transaction(fn () => $this->catalog->ensure($manifest, [$replacement]));
        DB::transaction(fn () => $this->writer->writeInstance([$replacement], $ids, $owner));

        $new = Project::where('uuid', $replacement->uuid)->firstOrFail();
        StudyEvent::create([
            'kind' => 'run_replaced',
            'level' => 'warn',
            'message' => "Run {$project->id} ({$plan->key}) replaced by project {$new->id}, key {$replacement->key}.",
            'project_id' => $project->id,
        ]);
        RunStudyProject::dispatch($new->id);

        return new Replacement($new, $replacement->key, $attempt);
    }

    /** @return array{0: ?string, 1: ?string} the run's study and scenario tag (`S03`) */
    private function tagsOf(Project $project): array
    {
        $tags = $project->tagValues()->with('category')->get();
        $named = fn (string $key) => $tags->first(fn ($value) => TagNames::same($value->category->name, config("study.tags.{$key}")))?->name;

        return [$named('study'), $named('scenario')];
    }

    /**
     * The plan of the run, whichever attempt of it the project is.
     *
     * @param  list<RunPlan>  $plans
     */
    private function planOf(Project $project, array $plans): ?RunPlan
    {
        foreach ($plans as $plan) {
            foreach (range(1, self::MAX_ATTEMPT) as $attempt) {
                if ($plan->attempt($attempt)->uuid === $project->uuid) {
                    return $plan;
                }
            }
        }

        return null;
    }

    /** @throws ControlRefused */
    private function nextAttempt(RunPlan $plan): int
    {
        $attempts = collect(range(1, self::MAX_ATTEMPT))->mapWithKeys(fn (int $n) => [$n => $plan->attempt($n)->uuid]);
        $existing = Project::whereIn('uuid', $attempts->all())->get()->keyBy(fn (Project $p) => $attempts->search($p->uuid));

        $marked = $this->giveUp->marked($existing->modelKeys());
        $running = $existing->first(fn (Project $p) => ! in_array($p->id, $marked, true));
        if ($running !== null) {
            throw new ControlRefused("Attempt of {$plan->key} still runs as project {$running->id}; it must be given up first.", 'attempt_running', ['key' => $plan->key, 'id' => $running->id]);
        }

        $attempt = collect(range(2, self::MAX_ATTEMPT))->first(fn (int $n) => ! $existing->has($n));

        if ($attempt === null) {
            throw new ControlRefused('A run has at most :a'.self::MAX_ATTEMPT.'.', 'attempt_range', ['max' => self::MAX_ATTEMPT]);
        }

        return $attempt;
    }
}

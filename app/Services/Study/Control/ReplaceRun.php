<?php

namespace App\Services\Study\Control;

use App\Models\Project;
use App\Models\StudyEvent;
use App\Models\StudyWave;
use App\Models\User;
use App\Services\Study\Planning\Catalog;
use App\Services\Study\Planning\Planner;
use App\Services\Study\Planning\RunPlan;
use App\Services\Study\Planning\WaveWriter;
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
 * The plan is recomputed, not stored: the Planner is a pure function of the wave's manifest
 * (no database, no global RNG), the same call WaveWriter::write() made.
 */
final class ReplaceRun
{
    /** PlanCheck accepts every attempt up to it, so a replacement is no stray. */
    public const MAX_ATTEMPT = 9;

    public function __construct(
        private readonly GiveUp $giveUp,
        private readonly WaveWriter $writer,
        private readonly Catalog $catalog,
        private readonly QueuedRuns $queuedRuns,
        private readonly RunQueue $runQueue,
    ) {}

    /**
     * @param  (callable(string): void)|null  $warn  told when a stale unique lock was released
     *
     * @throws ControlRefused
     */
    public function replace(Project $project, ?callable $warn = null): Replacement
    {
        if (! $this->giveUp->isMarked($project)) {
            throw new ControlRefused("Run {$project->id} is not given up; study:continue or let it run. A replacement is only for a given-up run.", 'not_given_up', ['id' => $project->id]);
        }

        $wave = $this->waveOf($project);

        if ($wave === null) {
            throw new ControlRefused("Run {$project->id} carries no study and wave tag of a planned wave.", 'no_wave', ['id' => $project->id]);
        }

        $manifest = $wave->manifest();
        $plan = $this->planOf($project, (new Planner)->plan($manifest, $wave->first_scenario, $wave->last_scenario));

        if ($plan === null) {
            throw new ControlRefused("Run {$project->id} is not in the plan of wave {$wave->number}; its uuid matches no planned run.", 'not_in_plan', ['id' => $project->id, 'wave' => $wave->number]);
        }

        $attempt = $this->nextAttempt($plan);
        $replacement = $plan->attempt($attempt);
        $problems = $this->writer->problems($manifest, [$replacement]);

        if ($problems !== []) {
            throw new ControlRefused(implode("\n", $problems), 'plan_problems', ['problems' => implode(' ', $problems)]);
        }

        $owner = User::find($project->user_id) ?? $wave->user;
        $ids = DB::transaction(fn () => $this->catalog->ensure($manifest, [$replacement], $wave->number));
        DB::transaction(fn () => $this->writer->writeInstance([$replacement], $ids, $owner, $wave->number, $wave->group?->id));

        $new = Project::where('uuid', $replacement->uuid)->firstOrFail();
        StudyEvent::create([
            'kind' => 'run_replaced',
            'level' => 'warn',
            'message' => "Run {$project->id} ({$plan->key}) replaced by project {$new->id}, key {$replacement->key}.",
            'project_id' => $project->id,
        ]);
        $this->runQueue->queue($new->id, $this->queuedRuns->ids(), $warn);

        return new Replacement($new, $replacement->key, $attempt);
    }

    private function waveOf(Project $project): ?StudyWave
    {
        $tags = $project->tagValues()->with('category')->get();
        $named = fn (string $key) => $tags->first(fn ($value) => TagNames::same($value->category->name, config("study.tags.{$key}")))?->name;
        $study = $named('study');
        $number = $named('wave');

        return $study === null || ! ctype_digit((string) $number) ? null : StudyWave::where('study', $study)->where('number', (int) $number)->first();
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

<?php

namespace App\Console\Commands\Study;

use App\Models\Project;
use App\Models\StudyEvent;
use App\Models\StudyWave;
use App\Models\User;
use App\Services\Study\Control\GiveUp;
use App\Services\Study\Control\QueuedRuns;
use App\Services\Study\Control\RunQueue;
use App\Services\Study\Planning\Catalog;
use App\Services\Study\Planning\Planner;
use App\Services\Study\Planning\RunPlan;
use App\Services\Study\Planning\WaveWriter;
use App\Services\Tags\TagNames;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Thesis study, see docs/study.md.
 *
 * An emergency tool: a run that cannot get through is written again from its own plan,
 * identical in personas, seats, seed, topic, model, budget and pipeline, under the key
 * `...:a2` (at most `:a3`). The old run stays given up and in the export. The paper treats
 * a replacement as a noted deviation; study:continue is the normal way back.
 *
 * The plan is recomputed, not stored: the Planner is a pure function of the wave's manifest
 * (no database, no global RNG), the same call WaveWriter::write() made.
 */
class ReplaceStudyRun extends Command
{
    private const MAX_ATTEMPT = 3;

    protected $signature = 'study:replace
        {project : Id of a given-up run of a study wave}
        {--attempt= : Force the attempt number (2 or 3); without it the next free one}';

    protected $description = 'Write a given-up study run again as an identical replacement (key suffix :a2, :a3) and queue it.';

    public function handle(GiveUp $giveUp, WaveWriter $writer, Catalog $catalog, QueuedRuns $queuedRuns, RunQueue $runQueue): int
    {
        $project = Project::find($this->argument('project'));

        if ($project === null) {
            return $this->refuse("Unknown project {$this->argument('project')}.");
        }

        if (! $giveUp->isMarked($project)) {
            return $this->refuse("Run {$project->id} is not given up; study:continue or let it run. A replacement is only for a given-up run.");
        }

        $wave = $this->waveOf($project);

        if ($wave === null) {
            return $this->refuse("Run {$project->id} carries no study and wave tag of a planned wave.");
        }

        $manifest = $wave->manifest();
        $plan = $this->planOf($project, (new Planner)->plan($manifest, $wave->first_scenario, $wave->last_scenario));

        if ($plan === null) {
            return $this->refuse("Run {$project->id} is not in the plan of wave {$wave->number}; its uuid matches no planned run.");
        }

        $attempt = $this->nextAttempt($plan, $giveUp);

        if (is_string($attempt)) {
            return $this->refuse($attempt);
        }

        $replacement = $plan->attempt($attempt);
        $problems = $writer->problems($manifest, [$replacement]);

        if ($problems !== []) {
            return $this->refuse(implode("\n", $problems));
        }

        $owner = User::find($project->user_id) ?? $wave->user;
        $ids = DB::transaction(fn () => $catalog->ensure($manifest, [$replacement], $wave->number));
        DB::transaction(fn () => $writer->writeInstance([$replacement], $ids, $owner, $wave->number, $wave->group?->id));

        $new = Project::where('uuid', $replacement->uuid)->firstOrFail();
        StudyEvent::create([
            'kind' => 'run_replaced',
            'level' => 'warn',
            'message' => "Run {$project->id} ({$plan->key}) replaced by project {$new->id}, key {$replacement->key}.",
            'project_id' => $project->id,
        ]);
        $runQueue->queue($new->id, $queuedRuns->ids(), $this->warn(...));

        $this->info("Replacement project {$new->id}, key {$replacement->key}, queued. Run {$project->id} stays given up.");

        return self::SUCCESS;
    }

    private function refuse(string $message): int
    {
        $this->error($message);

        return self::FAILURE;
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

    /** @return int|string the attempt to write, or why none may be */
    private function nextAttempt(RunPlan $plan, GiveUp $giveUp): int|string
    {
        $attempts = collect(range(1, self::MAX_ATTEMPT))->mapWithKeys(fn (int $n) => [$n => $plan->attempt($n)->uuid]);
        $existing = Project::whereIn('uuid', $attempts->all())->get()->keyBy(fn (Project $p) => $attempts->search($p->uuid));

        $running = $existing->first(fn (Project $p) => ! $giveUp->isMarked($p));
        if ($running !== null) {
            return "Attempt of {$plan->key} still runs as project {$running->id}; it must be given up first.";
        }

        $attempt = $this->option('attempt') !== null
            ? (int) $this->option('attempt')
            : collect(range(2, self::MAX_ATTEMPT + 1))->first(fn (int $n) => ! $existing->has($n));

        return match (true) {
            $attempt < 2 || $attempt > self::MAX_ATTEMPT => 'A run has at most :a'.self::MAX_ATTEMPT.", not :a{$attempt}.",
            $existing->has($attempt) => "Attempt :a{$attempt} of {$plan->key} exists as project {$existing[$attempt]->id}.",
            default => $attempt,
        };
    }
}

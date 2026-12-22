<?php

namespace App\Services\Study\Control;

use App\Actions\Projects\OpenProject;
use App\Jobs\RunStudyProject;
use App\Models\Project;
use App\Models\StudyEvent;
use App\Models\StudyRun;
use App\Models\User;
use App\Services\Study\Studies\Run;
use App\Services\Study\Studies\Studies;
use App\Services\Study\StudyRuns;
use Illuminate\Support\Facades\DB;

/**
 * Opens a given-up run again as attempt `:a2` to `:a9`: a copy of the stored run (topic, settings, seats, tags),
 * identical except key, uuid and title. The study's plan only names the run; its draw is never used.
 */
final class ReplaceRun
{
    /** The highest replacement attempt (:a2 to :a9). */
    public const MAX_ATTEMPT = 9;

    public function __construct(
        private readonly GiveUp $giveUp,
        private readonly OpenProject $openProject,
    ) {}

    /**
     * @throws ControlRefused
     */
    public function replace(Project $project): Replacement
    {
        if (! $this->giveUp->isMarked($project)) {
            throw new ControlRefused("Run {$project->id} is not given up; study:continue or let it run. A replacement is only for a given-up run.", 'not_given_up', ['id' => $project->id]);
        }

        [$study, $batch] = $this->tagsOf($project);

        if ($study === null || $batch === null) {
            throw new ControlRefused("Run {$project->id} carries no study and batch tag.", 'no_study', ['id' => $project->id]);
        }

        $registered = Studies::find($study);

        if ($registered === null) {
            throw new ControlRefused("No registered study is called {$study} (config study.studies).", 'unknown_study', ['study' => $study]);
        }

        $plan = in_array($batch, $registered->batches(), true) ? $this->planOf($project, $registered->plan($batch)) : null;

        if ($plan === null) {
            throw new ControlRefused("Run {$project->id} is not in the plan of study {$study}; its uuid matches no planned run.", 'not_in_plan', ['id' => $project->id, 'study' => $study]);
        }

        $attempt = $this->nextAttempt($plan);
        $replacement = $plan->withAttempt($attempt);
        $new = DB::transaction(fn () => $this->copy($project, $replacement));
        StudyEvent::create([
            'kind' => 'run_replaced',
            'level' => 'warn',
            'message' => "Run {$project->id} ({$plan->key()}) replaced by project {$new->id}, key {$replacement->key()}.",
            'project_id' => $project->id,
        ]);
        RunStudyProject::dispatch($new->id);

        return new Replacement($new, $replacement->key(), $attempt);
    }

    private function copy(Project $project, Run $replacement): Project
    {
        $owner = User::findOrFail($project->user_id);
        $columns = $project->only(['description', 'model', 'pipeline', 'turn_budget', 'summarize_threshold', 'summarize_oldest']);
        $tags = array_diff_key($project->tagSelection(), array_flip(StudyRuns::categoryIds('superseded')));

        $copy = $this->openProject->handle($owner, ['title' => $replacement->title()] + $columns, $project->contributingExperts()->all(), $tags, $project->attributeVisibilities());
        StudyRun::create(['project_id' => $copy->id, 'uuid' => $replacement->uuid()]);
        $copy->fileInGroupFor($owner, $project->groupIdFor($owner));

        return $copy;
    }

    /** @return array{0: ?string, 1: ?string} the run's study and batch tag (`S03`) */
    private function tagsOf(Project $project): array
    {
        $tags = $project->tagValues()->with('category')->get();
        $named = fn (string $key) => $tags->first(fn ($value) => StudyRuns::isCategory($value->category->name, $key))?->name;

        return [$named('study'), $named('batch')];
    }

    /**
     * The plan of the run, whichever attempt of it the project is.
     *
     * @param  list<Run>  $plans
     */
    private function planOf(Project $project, array $plans): ?Run
    {
        $ownUuid = StudyRun::where('project_id', $project->id)->value('uuid');

        foreach ($plans as $plan) {
            foreach (range(1, self::MAX_ATTEMPT) as $attempt) {
                if ($plan->withAttempt($attempt)->uuid() === $ownUuid) {
                    return $plan;
                }
            }
        }

        return null;
    }

    /** @throws ControlRefused */
    private function nextAttempt(Run $plan): int
    {
        $attempts = collect(range(1, self::MAX_ATTEMPT))->mapWithKeys(fn (int $n) => [$n => $plan->withAttempt($n)->uuid()]);
        $uuids = StudyRun::whereIn('uuid', $attempts->all())->pluck('uuid', 'project_id');
        $existing = Project::findMany($uuids->keys())->keyBy(fn (Project $p) => $attempts->search($uuids[$p->id]));

        $marked = $this->giveUp->marked($existing->modelKeys());
        $running = $existing->first(fn (Project $p) => ! in_array($p->id, $marked, true));
        if ($running !== null) {
            throw new ControlRefused("Attempt of {$plan->key()} still runs as project {$running->id}; it must be given up first.", 'attempt_running', ['key' => $plan->key(), 'id' => $running->id]);
        }

        $attempt = collect(range(2, self::MAX_ATTEMPT))->first(fn (int $n) => ! $existing->has($n));

        if ($attempt === null) {
            throw new ControlRefused('A run has at most :a'.self::MAX_ATTEMPT.'.', 'attempt_range', ['max' => self::MAX_ATTEMPT]);
        }

        return $attempt;
    }
}

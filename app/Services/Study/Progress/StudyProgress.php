<?php

namespace App\Services\Study\Progress;

use App\Discussion\Metrics\SpokenTurns;
use App\Discussion\Values\JobStatus;
use App\Jobs\RunStudyProject;
use App\Models\JobLog;
use App\Models\Project;
use App\Models\StudyEvent;
use App\Services\Study\Control\GiveUp;
use App\Services\Study\Control\QueuedRuns;
use App\Services\Study\StudyRuns;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Thesis study, see docs/study.md.
 *
 * Where a study stands, for the dashboards: how many runs are done, per batch and in all, how fast turns come in,
 * whether the workers still move, what went wrong in the last hour. Generic: a run is a project with the study's
 * `study` tag, a batch its batch tag. What a study's design adds (a grid, shares) is its own dashboard's business.
 */
class StudyProgress
{
    private const CURRENT_RUNS = 10;

    public function __construct(private readonly SpokenTurns $spokenTurns, private readonly GiveUp $giveUp) {}

    /**
     * @param  string|null  $study  null: the runs of every study
     * @return array<string, mixed> see the keys below
     */
    public function read(?string $study = null): array
    {
        $projects = ($study === null ? $this->studyRuns() : StudyRuns::of($study))->get(['id', 'pipeline', 'turn_budget']);
        $spoken = $this->spokenTurns->counts($projects);
        $batches = $this->batchOf($projects->modelKeys());
        // The superseded tag, not failed_jobs: a job failed while being reserved leaves a row there for a run that goes on.
        $givenUp = array_fill_keys($this->giveUp->marked($projects->modelKeys()), true);

        $runs = $projects->map(fn (Project $project) => [
            'id' => $project->id,
            'pipeline' => $project->pipeline,
            'batch' => $batches[$project->id] ?? null,
            'spoken' => $spoken[$project->id] ?? 0,
            'budget' => (int) $project->turn_budget,
            'remaining' => max(0, (int) $project->turn_budget - ($spoken[$project->id] ?? 0)),
            'state' => $this->state($spoken[$project->id] ?? 0, (int) $project->turn_budget, isset($givenUp[$project->id])),
        ]);

        // A given-up run that ReplaceRun replaced (run_replaced event) is no run of the study any more.
        $replaced = StudyEvent::where('kind', 'run_replaced')->whereIn('project_id', $runs->where('state', 'given_up')->pluck('id'))
            ->pluck('project_id')->flip();
        $runs = $runs->reject(fn (array $run) => isset($replaced[$run['id']]))->values();

        $ids = $projects->modelKeys();
        $turnsLastHour = JobLog::whereIn('project_id', $ids)->whereNotNull('words')->where('finished_at', '>=', now()->subHour())->count();
        $lastTurnAt = JobLog::whereIn('project_id', $ids)->max('finished_at');
        $remaining = $runs->where('state', '!=', 'given_up')->sum('remaining');
        $silent = $remaining > 0 && ($lastTurnAt === null || now()->diffInMinutes($lastTurnAt, true) > config('study.stale_after_minutes'));

        return [
            'runs' => $runs,
            'totals' => $this->counts($runs),
            'batches' => $this->perBatch($runs),
            'turnsPerHour' => $turnsLastHour,
            'hoursLeft' => $turnsLastHour > 0 ? $remaining / $turnsLastHour : null,
            'lastTurnAt' => $lastTurnAt,
            'remaining' => $remaining,
            // Parked runs wait by design: a standstill needs at least one open run that is not parked.
            'stale' => $silent && ! $this->allParked($runs->where('state', '!=', 'given_up')->where('remaining', '>', 0)->pluck('id')),
            'current' => $this->current($runs->where('state', 'started')),
            'disruptions' => $this->disruptions($ids),
            'queued' => count(app(QueuedRuns::class)->ids()),
            'failedJobs' => DB::table('failed_jobs')->where('queue', RunStudyProject::CONNECTION)->latest('failed_at')->limit(20)->get(['payload', 'exception', 'failed_at'])
                ->map(fn ($row) => ['project' => QueuedRuns::projectIdIn($row->payload), 'reason' => strtok($row->exception, "\n"), 'at' => $row->failed_at])
                ->all(),
        ];
    }

    /** @return Builder<Project> every project with a `study` tag */
    private function studyRuns(): Builder
    {
        return Project::whereHas('tagValues', fn ($tagged) => $tagged->whereIn('tag_values.tag_category_id', StudyRuns::categoryIds('study')));
    }

    /**
     * @param  list<int>  $projectIds
     * @return array<int, string> project id => value of its batch tag; a run without one is left out
     */
    private function batchOf(array $projectIds): array
    {
        return DB::table('taggables')
            ->join('tag_values', 'tag_values.id', '=', 'taggables.tag_value_id')
            ->where('taggables.taggable_type', (new Project)->getMorphClass())
            ->whereIn('taggables.tag_category_id', StudyRuns::categoryIds('batch'))
            ->whereIn('taggables.taggable_id', $projectIds)
            ->pluck('tag_values.name', 'taggables.taggable_id')
            ->all();
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $runs
     * @return array{total: int, done: int, started: int, open: int, given_up: int}
     */
    private function counts(Collection $runs): array
    {
        return array_merge(['total' => $runs->count(), 'done' => 0, 'started' => 0, 'open' => 0, 'given_up' => 0], $runs->countBy('state')->all());
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $runs
     * @return array<string, array{total: int, done: int, started: int, open: int, given_up: int}> batch => counts, naturally sorted
     */
    private function perBatch(Collection $runs): array
    {
        $batches = $runs->whereNotNull('batch')->groupBy('batch')->map(fn (Collection $of) => $this->counts($of))->all();
        uksort($batches, 'strnatcmp');

        return $batches;
    }

    /** @param  Collection<int, int>  $openIds */
    private function allParked(Collection $openIds): bool
    {
        if ($openIds->isEmpty()) {
            return false;
        }

        $parked = app(QueuedRuns::class)->parked();

        return $openIds->every(fn (int $id) => isset($parked[$id]));
    }

    /**
     * The started runs by latest job_log, at most CURRENT_RUNS: what the workers touched last.
     *
     * @return list<array{id: int, pipeline: string, spoken: int, budget: int}>
     */
    private function current(Collection $started): array
    {
        $byId = $started->keyBy('id');

        return JobLog::whereIn('project_id', $byId->keys())->groupBy('project_id')
            ->selectRaw('project_id, max(id) as last_id')->orderByDesc('last_id')->limit(self::CURRENT_RUNS)
            ->pluck('project_id')
            ->map(fn (int $id) => array_intersect_key($byId[$id], array_flip(['id', 'pipeline', 'spoken', 'budget'])))
            ->all();
    }

    private function state(int $spoken, int $budget, bool $givenUp): string
    {
        return match (true) {
            $spoken >= $budget => 'done',
            $givenUp => 'given_up',
            $spoken > 0 => 'started',
            default => 'open',
        };
    }

    /** "interrupted: RateLimitedException" => count, over the last hour; the class only, never the message */
    private function disruptions(array $projectIds): array
    {
        return JobLog::whereIn('project_id', $projectIds)
            ->whereIn('status', [JobStatus::Failed, JobStatus::Interrupted])
            ->where('finished_at', '>=', now()->subHour())
            ->get(['status', 'error'])
            ->countBy(fn (JobLog $log) => $log->status->value.': '.ErrorClass::of($log->error))
            ->sortDesc()
            ->all();
    }
}

<?php

namespace App\Discussion\Metrics;

use App\Discussion\Values\JobStatus;
use App\Discussion\Values\TurnRange;
use App\Models\Expert;
use App\Models\JobLog;
use App\Models\Project;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;
use WeakMap;

/**
 * The counting rules: a turn is spoken when words is not null (never by status), public text
 * only, in words. Every seated expert appears even at zero, plus leavers who spoke.
 */
class SpokenTurns
{
    /** @var WeakMap<Project, Collection<int, Expert>>|null */
    private ?WeakMap $leavers = null;

    /**
     * The project's spoken turns. Unordered: a caller that aggregates needs no
     * order, and one that walks the turns calls inOrder().
     *
     * @return Builder<JobLog>
     */
    public function of(Project $project): Builder
    {
        return $this->spoken()->where('project_id', $project->id);
    }

    /**
     * How many turns each run spoke, in one query. Runs without a spoken turn
     * are absent from the result, not zero.
     *
     * @param  iterable<Project>  $projects
     * @param  QueryBuilder|null  $experts  a subquery of expert ids: count only their turns
     * @return array<int, int> project id => spoken turns
     */
    public function counts(iterable $projects, ?QueryBuilder $experts = null): array
    {
        $ids = collect($projects)->map(fn (Project $project) => $project->id)->all();

        return $this->spoken()
            ->whereIn('project_id', $ids)
            ->when($experts !== null, fn (Builder $query) => $query->whereIn('expert_id', $experts))
            ->selectRaw('project_id, count(*) as turns')
            ->groupBy('project_id')
            ->pluck('turns', 'project_id')
            ->map(fn ($turns) => (int) $turns)
            ->all();
    }

    /**
     * Who spoke in each run, in one query: the experts with at least one spoken turn.
     *
     * @param  iterable<Project>  $projects
     * @return array<int, list<int>> project id => expert ids
     */
    public function speakers(iterable $projects): array
    {
        $ids = collect($projects)->map(fn (Project $project) => $project->id)->all();

        return $this->spoken()
            ->whereIn('project_id', $ids)
            ->distinct()
            ->get(['project_id', 'expert_id'])
            ->groupBy('project_id')
            ->map(fn (Collection $rows) => $rows->pluck('expert_id')->map(fn ($id) => (int) $id)->all())
            ->all();
    }

    /** @return Builder<JobLog> the counting rule itself, for every run */
    private function spoken(): Builder
    {
        return JobLog::query()->whereNotNull('words')->whereNotNull('expert_id');
    }

    /**
     * The spoken turns in the order they were taken. turn_index first, because
     * that is the runner's own count; the id breaks a tie for rows written
     * before turn_index existed.
     *
     * @return Builder<JobLog>
     */
    public function inOrder(Project $project): Builder
    {
        return $this->of($project)->orderBy('turn_index')->orderBy('id');
    }

    /**
     * Spoken turns inside the window, in order; null means the whole run. The only place a
     * window is applied.
     *
     * @return Builder<JobLog>
     */
    public function window(Project $project, ?TurnRange $turns = null): Builder
    {
        $turns ??= new TurnRange;

        // SQLite rejects an OFFSET without a LIMIT, so an open window gets the largest one.
        return $this->inOrder($project)
            ->offset($turns->from - 1)
            ->limit($turns->to === null ? PHP_INT_MAX : max(0, $turns->to - $turns->from + 1));
    }

    /** Failed turns without words, reported as a failure rate (Campedelli2024). */
    public function failedWithoutSpeaking(Project $project): int
    {
        return JobLog::where('project_id', $project->id)
            ->where('status', JobStatus::Failed)
            ->whereNull('words')
            ->count();
    }

    /**
     * Seated experts in seat order, then leavers who spoke (seat null), so shares sum to 1.
     * Leavers are found over the whole run, never per window.
     *
     * @return Collection<int, Expert>
     */
    public function participants(Project $project): Collection
    {
        $seated = $project->contributingExperts()
            ->sortBy(fn (Expert $expert) => $expert->pivot?->seat ?? PHP_INT_MAX)
            ->values();

        // Read once per project instance, as contributingExperts() is: the
        // totals, the window and the curve of one answer ask for the same run.
        $this->leavers ??= new WeakMap;
        $this->leavers[$project] ??= Expert::query()
            ->whereIn('id', $this->of($project)->whereNotIn('expert_id', $seated->modelKeys())->select('expert_id'))
            ->orderBy('id')
            ->get();

        return $seated->concat($this->leavers[$project])->values();
    }
}

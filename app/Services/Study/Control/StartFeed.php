<?php

namespace App\Services\Study\Control;

use App\Models\JobLog;
use App\Models\Project;
use App\Models\StudyWave;
use Illuminate\Support\Collection;

/**
 * Thesis study, see docs/study.md.
 *
 * Starts the scenario feed on a wave: what `study:queue --wave=N --by-scenario` does, shared with
 * the dashboard. Queues the open runs of the lowest scenario that has some, then writes the feed
 * state (in that order, so no study:feed tick sees the scenario without job rows).
 */
final class StartFeed
{
    public function __construct(
        private readonly OpenScenarios $scenarios,
        private readonly QueueRuns $queueRuns,
        private readonly ScenarioFeed $feed,
    ) {}

    /**
     * @param  (callable(string): void)|null  $warn
     * @param  bool  $replace  false refuses while another feed is active (the dashboard); the console replaces it
     *
     * @throws ControlRefused
     */
    public function start(StudyWave $wave, ?string $seed = null, ?callable $warn = null, bool $replace = true): FeedStart
    {
        $active = $this->feed->state();

        if (! $replace && $active !== null) {
            throw new ControlRefused(
                "A feed is already active (scenario {$active['scenario']}); stop it first.",
                'feed_active',
                ['scenario' => $active['scenario']],
            );
        }

        // The dashboard offers only startable waves: a stale modal or a direct call must not start another one.
        // The console may restart a started wave (replacing its feed), so it is not checked there.
        if (! $replace && ! $this->startable()->contains('id', $wave->id)) {
            throw new ControlRefused("Wave {$wave->number} is not startable (not applied, no open runs or already started).", 'not_startable', ['wave' => $wave->number]);
        }

        $next = $this->scenarios->next($wave);

        if ($next === null) {
            throw new ControlRefused("Wave {$wave->number} has no open runs; no feed started.", 'no_open_runs', ['wave' => $wave->number]);
        }

        [$scenario, $ids] = $next;
        $projects = Project::whereKey($ids)->get();

        // Like study:queue with explicit ids: an id that does not exist is a failure, and no feed state is written.
        if ($projects->count() !== count($ids)) {
            $missing = implode(', ', array_diff($ids, $projects->modelKeys()));

            throw new ControlRefused("Runs not found: {$missing}; no feed started.", 'unknown_runs', ['ids' => $missing]);
        }

        $report = $this->queueRuns->queue($projects, $seed, $warn);
        $this->feed->start($wave->id, $scenario, $seed);

        return new FeedStart($scenario, $report);
    }

    /**
     * The waves of the newest study the dashboard offers: applied, with open runs, and not started
     * yet (no run has a job log). The cheap started check goes first, `next()` reads every run.
     *
     * @return Collection<int, StudyWave>
     */
    public function startable(): Collection
    {
        $study = StudyWave::latest('id')->value('study');

        if ($study === null) {
            return new Collection;
        }

        return StudyWave::where('study', $study)->whereNotNull('applied_at')->orderBy('number')->get()
            ->filter(fn (StudyWave $wave) => ! JobLog::whereIn('project_id', $wave->runs()->select('projects.id'))->exists()
                && $this->scenarios->next($wave) !== null)
            ->values();
    }
}

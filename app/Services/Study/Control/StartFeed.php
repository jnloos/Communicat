<?php

namespace App\Services\Study\Control;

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
     *
     * @throws ControlRefused
     */
    public function start(StudyWave $wave, ?string $seed = null, ?callable $warn = null): FeedStart
    {
        $active = $this->feed->state();

        // One feed at a time, for every caller: replacing one silently would leave its scenario queued.
        if ($active !== null) {
            throw new ControlRefused(
                "A feed is already active (scenario {$active['scenario']}); stop it first (study:feed --stop).",
                'feed_active',
                ['scenario' => $active['scenario']],
            );
        }

        // A wave without applied_at is still being written; its runs are not complete yet.
        if ($wave->applied_at === null) {
            throw new ControlRefused("Wave {$wave->number} is not applied yet; no feed started.", 'not_startable', ['wave' => $wave->number]);
        }

        $next = $this->scenarios->next($wave);

        if ($next === null) {
            throw new ControlRefused("Wave {$wave->number} has no open runs; no feed started.", 'no_open_runs', ['wave' => $wave->number]);
        }

        [$scenario, $ids] = $next;
        $report = $this->queueRuns->queue(Project::whereKey($ids)->get(), $seed, $warn);
        $this->feed->start($wave->id, $scenario, $seed);

        return new FeedStart($scenario, $report);
    }

    /**
     * The waves of the newest study the dashboard offers: applied and with open runs.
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
            ->filter(fn (StudyWave $wave) => $this->scenarios->next($wave) !== null)
            ->values();
    }
}

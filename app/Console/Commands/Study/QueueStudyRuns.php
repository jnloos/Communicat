<?php

namespace App\Console\Commands\Study;

use App\Discussion\Metrics\SpokenTurns;
use App\Models\Project;
use App\Models\StudyWave;
use App\Services\Study\Control\GiveUp;
use App\Services\Study\Control\OpenScenarios;
use App\Services\Study\Control\PauseFlag;
use App\Services\Study\Control\QueuedRuns;
use App\Services\Study\Control\RunQueue;
use App\Services\Study\Control\ScenarioFeed;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Random\Engine\Xoshiro256StarStar;
use Random\Randomizer;

/**
 * Queues every unfinished run of a batch on the `study` queue, one RunStudyProject
 * each. Rerunning it is safe: finished and superseded runs are skipped, and a run
 * already queued is not queued again (the job is unique per project until it starts).
 *
 * --order-seed mixes the order reproducibly, so time on the clock is not tied to
 * a condition; record the seed with the batch.
 *
 * --by-scenario --wave=N starts the scenario feed (ScenarioFeed): only the lowest scenario of
 * the wave that has open runs is queued now; study:feed queues the next one when it is done.
 */
class QueueStudyRuns extends Command
{
    use SelectsProjects;

    protected $signature = 'study:queue
        {projects?* : Project ids}
        {--group= : Every project in this sidebar group}
        {--order-seed= : Shuffle the queue order with this seed; without it, by id}
        {--wave= : With --by-scenario: the wave NUMBER, within the newest study}
        {--by-scenario : Start the scenario feed: queue the wave one scenario at a time, study:feed queues the next}';

    protected $description = 'Queue the unfinished study runs on the study queue.';

    public function handle(SpokenTurns $spokenTurns, GiveUp $giveUp, PauseFlag $pause, QueuedRuns $queuedRuns, RunQueue $runQueue): int
    {
        if ($this->option('by-scenario')) {
            if ($this->argument('projects') !== [] || $this->option('group') !== null) {
                $this->error('--by-scenario takes a --wave, not project ids or a --group.');

                return self::FAILURE;
            }

            return $this->startFeed();
        }

        if ($this->option('wave') !== null) {
            $this->error('--wave only goes with --by-scenario.');

            return self::FAILURE;
        }

        $projects = $this->projects();

        if ($projects === null) {
            return self::FAILURE;
        }

        $spoken = $spokenTurns->counts($projects);
        $superseded = $projects->whereIn('id', $giveUp->markedAmong($projects->modelKeys()));
        $candidates = $projects->whereNotIn('id', $superseded->modelKeys());
        $unbudgeted = $candidates->whereNull('turn_budget');
        $open = $candidates->whereNotNull('turn_budget')
            ->filter(fn (Project $project) => ($spoken[$project->id] ?? 0) < $project->turn_budget);

        $pending = $queuedRuns->ids();
        $queued = count(array_filter($this->ordered($open), fn (Project $project) => $runQueue->queue($project->id, $pending, $this->warn(...))));

        foreach ($unbudgeted as $project) {
            $this->warn("Skipped project {$project->id}: no turn budget, a study job would never end.");
        }

        if ($pause->active()) {
            $this->warn('Study is paused: the runs are queued, but no worker takes them before study:resume.');
        }

        $this->table(['', ''], [
            ['Queued', $queued],
            ['Already queued', $open->count() - $queued],
            ['Already finished', $projects->count() - $open->count() - $unbudgeted->count() - $superseded->count()],
            ['Skipped, superseded', $superseded->count()],
            ['Skipped, no budget', $unbudgeted->count()],
            ['Order', $this->option('order-seed') === null ? 'by id' : 'shuffled, seed '.$this->option('order-seed')],
        ]);

        return self::SUCCESS;
    }

    private function startFeed(): int
    {
        $waveOption = $this->option('wave');
        $wave = $waveOption === null ? null : StudyWave::resolve((string) $waveOption);

        if ($wave === null) {
            $this->error($waveOption === null ? '--by-scenario needs --wave=<number>.' : "Unknown wave number {$waveOption} in the newest study.");

            return self::FAILURE;
        }

        $next = app(OpenScenarios::class)->next($wave);

        if ($next === null) {
            $this->error("Wave {$wave->number} has no open runs; no feed started.");

            return self::FAILURE;
        }

        [$scenario, $ids] = $next;
        $seed = $this->option('order-seed');
        // Queued before the feed exists, so no study:feed tick sees the scenario without job rows.
        if ($this->call('study:queue', ['projects' => $ids] + ($seed === null ? [] : ['--order-seed' => $seed])) !== self::SUCCESS) {
            $this->error('study:queue failed; no feed started.');

            return self::FAILURE;
        }

        app(ScenarioFeed::class)->start($wave->id, $scenario, $seed === null ? null : (string) $seed);
        $this->info("Feed started on wave id {$wave->id} (number {$wave->number}, study {$wave->study}), scenario {$scenario}; study:feed queues the next scenario when this one is done.");

        return self::SUCCESS;
    }

    /** @param Collection<int, Project> $projects */
    private function ordered(Collection $projects): array
    {
        $seed = $this->option('order-seed');
        $list = $projects->sortBy('id')->values()->all();

        if ($seed === null) {
            return $list;
        }

        return (new Randomizer(new Xoshiro256StarStar(hash('sha256', (string) $seed, binary: true))))->shuffleArray($list);
    }
}

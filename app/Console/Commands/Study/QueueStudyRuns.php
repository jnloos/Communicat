<?php

namespace App\Console\Commands\Study;

use App\Models\StudyWave;
use App\Services\Study\Control\ControlRefused;
use App\Services\Study\Control\PauseFlag;
use App\Services\Study\Control\QueueRuns;
use App\Services\Study\Control\StartFeed;
use Illuminate\Console\Command;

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

    public function handle(QueueRuns $queueRuns, PauseFlag $pause): int
    {
        $seed = $this->option('order-seed') === null ? null : (string) $this->option('order-seed');
        $code = $this->option('by-scenario') ? $this->startFeed($seed) : $this->queueProjects($queueRuns, $seed);

        if ($code === self::SUCCESS && $pause->active()) {
            $this->warn('Study is paused: the runs are queued, but no worker takes them before php artisan queue:continue study:study (or Resume on /study).');
        }

        return $code;
    }

    private function queueProjects(QueueRuns $queueRuns, ?string $seed): int
    {
        if ($this->option('wave') !== null) {
            $this->error('--wave only goes with --by-scenario.');

            return self::FAILURE;
        }

        $projects = $this->projects();

        if ($projects === null) {
            return self::FAILURE;
        }

        $report = $queueRuns->queue($projects, $seed);

        foreach ($report->unbudgeted as $id) {
            $this->warn("Skipped project {$id}: no turn budget, a study job would never end.");
        }

        $this->table(['', ''], [
            ['Queued', $report->queued],
            ['Already queued', $report->alreadyQueued],
            ['Already finished', $report->finished],
            ['Skipped, superseded', $report->superseded],
            ['Skipped, no budget', count($report->unbudgeted)],
            ['Order', $seed === null ? 'by id' : 'shuffled, seed '.$seed],
        ]);

        return self::SUCCESS;
    }

    private function startFeed(?string $seed): int
    {
        if ($this->argument('projects') !== [] || $this->option('group') !== null) {
            $this->error('--by-scenario takes a --wave, not project ids or a --group.');

            return self::FAILURE;
        }

        $waveOption = $this->option('wave');
        $wave = $waveOption === null ? null : StudyWave::resolve((string) $waveOption);

        if ($wave === null) {
            $this->error($waveOption === null ? '--by-scenario needs --wave=<number>.' : "Unknown wave number {$waveOption} in the newest study.");

            return self::FAILURE;
        }

        try {
            $start = app(StartFeed::class)->start($wave, $seed);
        } catch (ControlRefused $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info("Queued {$start->report->queued} runs, {$start->report->alreadyQueued} already queued.");
        $this->info("Feed started on wave id {$wave->id} (number {$wave->number}, study {$wave->study}), scenario {$start->scenario}; study:feed queues the next scenario when this one is done.");

        return self::SUCCESS;
    }
}

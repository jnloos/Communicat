<?php

namespace App\Console\Commands\Study;

use App\Services\Study\Control\ControlRefused;
use App\Services\Study\Control\PauseFlag;
use App\Services\Study\Control\QueueRuns;
use App\Services\Study\Control\StartFeed;
use App\Services\Study\Planning\BatchSelection;
use App\Services\Study\Studies\Studies;
use Illuminate\Console\Command;
use InvalidArgumentException;

/**
 * Two ways to queue study runs on the `study` queue, one RunStudyProject each. Rerunning is safe: finished and
 * superseded runs are skipped, and a run already queued is not queued again (the job is unique per project until
 * it starts).
 *
 * With a study name it starts the batch feed (BatchFeed): only the lowest batch that has open runs is queued now,
 * study:feed queues the next one when it is done; --batches restricts the feed to some batches. With --project
 * ids or a --group it queues exactly those runs.
 *
 * --order-seed mixes the order reproducibly, so time on the clock is not tied to
 * a condition; record the seed with the batch.
 */
class QueueStudyRuns extends Command
{
    use SelectsProjects;

    protected $signature = 'study:queue
        {study? : Start the batch feed on this study (its name, e.g. main)}
        {--batches= : With a study: all, one batch, a range S01-S03 or a list S01,S04; default all}
        {--project=* : Queue exactly this project id (repeatable)}
        {--group= : Queue every project in this sidebar group}
        {--order-seed= : Shuffle the queue order with this seed; without it, by id}';

    protected $description = 'Queue the unfinished study runs on the study queue, a study batch by batch or named runs.';

    public function handle(QueueRuns $queueRuns, PauseFlag $pause): int
    {
        $seed = $this->option('order-seed') === null ? null : (string) $this->option('order-seed');
        $code = $this->argument('study') === null ? $this->queueProjects($queueRuns, $seed) : $this->startFeed($seed);

        if ($code === self::SUCCESS && $pause->active()) {
            $this->warn('Study is paused: the runs are queued, but no worker takes them before php artisan queue:continue study:study (or Resume on /study).');
        }

        return $code;
    }

    private function queueProjects(QueueRuns $queueRuns, ?string $seed): int
    {
        if ($this->option('batches') !== null) {
            $this->error('--batches only goes with a study.');

            return self::FAILURE;
        }

        if ($this->option('project') === [] && $this->option('group') === null) {
            $this->error('Name a study, --project ids or a --group.');

            return self::FAILURE;
        }

        $projects = $this->projects($this->option('project'));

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
        if ($this->option('project') !== [] || $this->option('group') !== null) {
            $this->error('A study takes no --project ids and no --group.');

            return self::FAILURE;
        }

        $study = Studies::find($this->argument('study'));

        if ($study === null) {
            $this->error("No registered study is called {$this->argument('study')} (registered: ".implode(', ', Studies::names()).').');

            return self::FAILURE;
        }

        try {
            $batches = BatchSelection::parse($study, $this->option('batches') ?? 'all');
            $start = app(StartFeed::class)->start($study->name(), $batches === $study->batches() ? null : $batches, $seed);
        } catch (InvalidArgumentException|ControlRefused $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info("Queued {$start->report->queued} runs, {$start->report->alreadyQueued} already queued.");
        $this->info("Feed started on study {$start->study}, batch {$start->batch}; study:feed queues the next batch when this one is done.");

        return self::SUCCESS;
    }
}

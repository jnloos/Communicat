<?php

namespace App\Console\Commands\Study;

use App\Models\Project;
use App\Models\StudyEvent;
use App\Services\Study\Control\BatchFeed;
use App\Services\Study\Control\OpenBatches;
use App\Services\Study\Control\PauseFlag;
use App\Services\Study\Control\QueuedRuns;
use App\Services\Study\Control\QueueRuns;
use App\Services\Study\Watch\Alerts;
use App\Services\Study\Watch\Notifier;
use Illuminate\Console\Command;

/**
 * The batch feed's tick (scheduler, every minute): when no run of the current batch has a
 * job row a worker can take or has taken, queue the next batch with open runs. Parked runs wait
 * as delayed rows and do not hold the next batch back. Each step is a batch_done message (dashboard + Discord).
 */
class FeedStudy extends Command
{
    protected $signature = 'study:feed
        {--stop : End the feed by hand}
        {--status : Print the feed state}';

    protected $description = 'Queue the next batch when the current one is done (see study:queue {study}).';

    public function handle(BatchFeed $feed, PauseFlag $pause, OpenBatches $batches, QueuedRuns $queuedRuns, Notifier $notifier, Alerts $alerts): int
    {
        $state = $feed->state();

        if ($this->option('stop')) {
            $this->info($feed->stopByHand() ? 'Feed stopped; the queued runs go on.' : 'No feed was active.');

            return self::SUCCESS;
        }

        if ($this->option('status')) {
            $this->line($state === null ? 'No feed active.' : "Feed on study {$state['study']}, batch {$state['batch']}, order seed ".($state['order_seed'] ?? 'none').", started {$state['started_at']}.");

            return self::SUCCESS;
        }

        if ($state === null || $pause->active()) {
            return self::SUCCESS;
        }

        $study = $state['study'];

        if (array_intersect_key($queuedRuns->active(), array_flip($batches->runs($study, $state['batch']))) !== []) {
            return self::SUCCESS;
        }

        $all = $queuedRuns->ids();

        // A run of this or an earlier batch with no job row at all lost its chain (a bug ended it,
        // or it was written later): nothing else would queue it, so queue it now and look again next tick.
        $orphans = array_values(array_filter($batches->openUpTo($study, $state['batch'], $state['batches']), fn (int $id) => ! isset($all[$id])));

        if ($orphans !== []) {
            $this->queue($orphans, $state['order_seed']);
            $this->record('feed_requeued', 'Feed: queued '.count($orphans).' open runs without a job row again: '.implode(', ', $orphans).'.', 'warn');

            return self::SUCCESS;
        }

        $next = $batches->next($study, $state['batch'], $state['batches']);

        if ($next === null) {
            $feed->stop();
            $this->record('feed_done', "Feed done: study {$study} has no open runs after batch {$state['batch']}.");

            return self::SUCCESS;
        }

        [$batch, $ids] = $next;

        $this->queue($ids, $state['order_seed']);
        $feed->advance($batch);
        $notifier->send($alerts->batchDone($study, $state['batch'], $batch, count($ids)));

        return self::SUCCESS;
    }

    /** @param list<int> $ids */
    private function queue(array $ids, ?string $seed): void
    {
        app(QueueRuns::class)->queue(Project::whereKey($ids)->get(), $seed);
    }

    private function record(string $kind, string $message, string $level = 'info'): void
    {
        StudyEvent::create(['kind' => $kind, 'level' => $level, 'message' => $message]);
    }
}

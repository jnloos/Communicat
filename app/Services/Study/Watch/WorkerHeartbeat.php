<?php

namespace App\Services\Study\Watch;

use App\Jobs\RunStudyProject;
use Illuminate\Queue\Events\Looping;
use Illuminate\Support\Facades\Cache;

/**
 * Shared "a study worker is alive" signal, written from the queue loop at most every 15 s per process. Looping fires
 * even on an idle queue, unlike a signal written by jobs.
 */
class WorkerHeartbeat
{
    public const CACHE_KEY = 'study.worker.seen';

    private const EVERY_SECONDS = 15;

    private int $lastWrite = 0;

    public function handle(Looping $event): void
    {
        if ($event->connectionName !== RunStudyProject::CONNECTION || now()->timestamp - $this->lastWrite < self::EVERY_SECONDS) {
            return;
        }

        $this->lastWrite = now()->timestamp;
        Cache::put(self::CACHE_KEY, $this->lastWrite, 3600);
    }
}

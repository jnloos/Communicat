<?php

namespace App\Services\Study\Watch;

use App\Services\Study\Control\BreakerTripped;
use App\Services\Study\Control\PauseFlag;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Reports a breaker pause at once through the watcher's AlertBook entry, so only one of them sends. If it fails
 * inside a worker's turn, the watcher catches up within a minute.
 */
class AnnounceHalt
{
    public function __construct(private readonly PauseFlag $pause, private readonly AlertBook $book, private readonly Alerts $alerts) {}

    public function handle(BreakerTripped $event): void
    {
        try {
            if ($this->pause->active()) {
                $this->book->sync('paused', true, fn () => $this->alerts->paused($event->reason));
            }
        } catch (Throwable $e) {
            Log::warning('Study halt announcement failed, the watcher will catch up: '.$e->getMessage());
        }
    }
}

<?php

namespace App\Services\Study\Watch;

use App\Services\Study\Progress\StudySnapshot;
use Illuminate\Support\Facades\Cache;

/**
 * The checks of one minute over every study run. Each condition goes through the
 * AlertBook, which decides whether it is news.
 */
class StudyWatcher
{
    private const PAUSE_SEEN_KEY = 'study.pause.seen';

    public function __construct(private readonly AlertBook $book, private readonly Alerts $alerts) {}

    public function run(): void
    {
        $snapshot = StudySnapshot::read();

        $this->syncStandstill($snapshot);
        $this->book->sync('paused', $snapshot->paused, fn () => $this->alerts->paused());
        $this->book->sync('all_done', $snapshot->finished(), fn () => $this->alerts->allDone($snapshot), once: true);
        $this->book->sync('disk_low', $snapshot->diskLow(), fn () => $this->alerts->diskLow($snapshot));
    }

    /**
     * Skips the standstill check during a pause and for stale_after_minutes after it. The pause has its own alert,
     * and the last turn predates it.
     */
    private function syncStandstill(StudySnapshot $snapshot): void
    {
        if ($snapshot->paused) {
            Cache::forever(self::PAUSE_SEEN_KEY, now()->timestamp);

            return;
        }

        $pausedAt = Cache::get(self::PAUSE_SEEN_KEY);

        if ($pausedAt === null || now()->timestamp - $pausedAt >= config('study.stale_after_minutes') * 60) {
            $this->book->sync('standstill', $snapshot->standstill(), fn () => $this->alerts->standstill($snapshot));
        }
    }
}

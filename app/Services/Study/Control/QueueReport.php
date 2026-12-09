<?php

namespace App\Services\Study\Control;

/** What QueueRuns did: counts and run ids only. */
final readonly class QueueReport
{
    /** @param  list<int>  $unbudgeted  runs without a turn budget, never queued */
    public function __construct(
        public int $queued,
        public int $alreadyQueued,
        public int $finished,
        public int $superseded,
        public array $unbudgeted,
    ) {}
}

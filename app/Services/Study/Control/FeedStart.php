<?php

namespace App\Services\Study\Control;

/** What StartFeed did: the scenario queued first and what the queueing found. */
final readonly class FeedStart
{
    public function __construct(public string $scenario, public QueueReport $report) {}
}

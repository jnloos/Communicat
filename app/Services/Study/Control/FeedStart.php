<?php

namespace App\Services\Study\Control;

/** What StartFeed did: the study, the batch queued first and what the queueing found. */
final readonly class FeedStart
{
    public function __construct(public string $study, public string $batch, public QueueReport $report) {}
}

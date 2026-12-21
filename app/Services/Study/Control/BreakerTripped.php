<?php

namespace App\Services\Study\Control;

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Events\Dispatchable;

/** The breaker paused the study. Fired once per pause; AnnounceHalt listens. */
final class BreakerTripped
{
    use Dispatchable;

    public function __construct(
        public readonly string $signal,
        public readonly string $reason,
        public readonly ?int $projectId,
        public readonly CarbonImmutable $at,
    ) {}
}

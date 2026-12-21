<?php

namespace App\Discussion\Logging;

use Illuminate\Support\Facades\Log;
use Laravel\Ai\Events\ProviderFailedOver;

/**
 * Logs an error when the SDK reports a failover, since a run must stay in one model family.
 * With one provider the event only means a transient error.
 */
class GuardAgainstFailover
{
    public function handle(object $event): void
    {
        $what = $event instanceof ProviderFailedOver
            ? sprintf(' %s [%s] failed with %s.', $event->provider->name(), $event->model, $event->exception::class)
            : '';

        Log::error('An AI provider failover event fired.'.$what.' With one provider this is only a transient error and the run stays in its model family; if a second provider was configured, the run may no longer be homogeneous. Event: '.$event::class);
    }
}

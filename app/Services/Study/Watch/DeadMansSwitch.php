<?php

namespace App\Services\Study\Watch;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Pings healthchecks.io to prove scheduler, PHP and DB work, not the workers. Logs only the exception class: the
 * message holds the secret URL.
 */
class DeadMansSwitch
{
    public function ping(): void
    {
        $url = config('study.healthcheck_url');

        if (! $url) {
            return;
        }

        try {
            Http::timeout(5)->get($url);
        } catch (Throwable $e) {
            Log::warning('Study healthcheck ping failed: '.$e::class);
        }
    }
}

<?php

namespace App\Services\Study\Watch;

use Closure;
use Illuminate\Support\Facades\Cache;

/**
 * Keeps an alert from repeating every minute: sends when a condition becomes true and says all clear once
 * when it ends. The state lives in the cache (a persistent store, not `array`), not in the process.
 */
class AlertBook
{
    /** Ten years, as good as forever: Cache::add is atomic only with a TTL. */
    private const KEEP_SECONDS = 315_360_000;

    public function __construct(private readonly Notifier $notifier) {}

    /**
     * @param  Closure(): Alert  $alert  built only when something is sent
     * @param  bool  $once  one message per occurrence: no all clear, re-armed when inactive
     */
    public function sync(string $kind, bool $active, Closure $alert, bool $once = false): void
    {
        $key = "study.alert.{$kind}";

        if (! $active) {
            $since = Cache::pull($key);

            if ($since !== null && ! $once) {
                $this->notifier->send(new Alert($kind, AlertLevel::Ok, __('study.watch.recovered', [
                    'what' => __("study.watch.kind.{$kind}"),
                    'duration' => Alert::duration(intdiv(now()->timestamp - $since, 60)),
                ])));
            }

            return;
        }

        // The first claim wins, so a listener and the watcher cannot both send.
        if (Cache::add($key, now()->timestamp, self::KEEP_SECONDS)) {
            $this->notifier->send($alert());
        }
    }
}

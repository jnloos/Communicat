<?php

namespace App\Services\Study\Control;

use Illuminate\Support\Facades\Cache;

/**
 * Consecutive turns without a public contribution, over all runs. Cached with a 6 h TTL: losing it is harmless, and
 * yesterday's leftover cannot trip the breaker.
 */
class BreakerStreak
{
    private const KEY = 'study:breaker:streak';

    private const TTL_SECONDS = 6 * 3600;

    public function increment(): int
    {
        Cache::add(self::KEY, 0, self::TTL_SECONDS);

        return (int) Cache::increment(self::KEY);
    }

    public function reset(): void
    {
        Cache::forget(self::KEY);
    }

    public function count(): int
    {
        return (int) Cache::get(self::KEY, 0);
    }
}

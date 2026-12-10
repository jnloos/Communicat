<?php

namespace App\Services\Study\Control;

use App\Jobs\RunStudyProject;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;

/**
 * Whether the whole study is paused: Laravel's queue pause on the study queue (queue:pause study:study),
 * which keeps every worker from taking a job, plus why and since when in the cache.
 * Both live in the cache: cache:clear and optimize:clear lift a pause (docs/study.md: never clear the cache during the study).
 */
class PauseFlag
{
    private const STATE_KEY = 'study.pause.state';

    /** Ten years, as good as forever: Cache::add is atomic only with a TTL. */
    private const KEEP_SECONDS = 315_360_000;

    public function active(): bool
    {
        return Queue::isPaused(RunStudyProject::CONNECTION, RunStudyProject::CONNECTION);
    }

    public function state(): ?PauseState
    {
        if (! $this->active()) {
            return null;
        }

        $json = Cache::get(self::STATE_KEY);

        return is_string($json) ? PauseState::fromJson($json, CarbonImmutable::now()) : PauseState::unreadable(CarbonImmutable::now());
    }

    /** True only when this call set the pause: the atomic add lets exactly one of several workers tripping at once win, and the first reason stays. */
    public function pause(string $reason, string $signal, PauseSource $source): bool
    {
        $json = (new PauseState($reason, $signal, $source, CarbonImmutable::now()))->toJson();

        if (! Cache::add(self::STATE_KEY, $json, self::KEEP_SECONDS)) {
            if ($this->active()) {
                return false;
            }
            // A reason left over from a pause someone lifted with queue:continue.
            Cache::put(self::STATE_KEY, $json, self::KEEP_SECONDS);
        }

        Queue::pause(RunStudyProject::CONNECTION, RunStudyProject::CONNECTION);

        return true;
    }

    /** Use CircuitBreaker::resume() to also reset the streak. */
    public function resume(): void
    {
        Queue::resume(RunStudyProject::CONNECTION, RunStudyProject::CONNECTION);
        Cache::forget(self::STATE_KEY);
    }
}

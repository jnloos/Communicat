<?php

namespace App\Services\Study\Control;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Thesis study, see docs/study.md.
 *
 * Whether the study is fed scenario by scenario, and which scenario is queued now: a file,
 * storage/app/study/feed.json by default, for the same reason as the pause flag (cache:clear
 * must not end a feed). No lock: start, advance and stop racing is not guarded (hand commands and
 * a one-minute tick; the last write wins). study:queue --by-scenario starts it, study:feed advances it.
 */
class ScenarioFeed
{
    /** @return array{wave: int, scenario: string, order_seed: string|null, started_at: string}|null wave is the StudyWave id */
    public function state(): ?array
    {
        $json = @file_get_contents($this->path());

        if ($json === false) {
            return null;
        }

        $state = json_decode($json, true);

        if (! is_array($state) || ! is_int($state['wave'] ?? null) || ! is_string($state['scenario'] ?? null)
            || ! is_string($state['started_at'] ?? null) || ! (($state['order_seed'] ?? null) === null || is_string($state['order_seed']))) {
            Log::warning("Study feed: {$this->path()} is corrupt; treated as no feed.");

            return null;
        }

        return $state;
    }

    public function start(int $waveId, string $scenario, ?string $orderSeed): void
    {
        $this->write(['wave' => $waveId, 'scenario' => $scenario, 'order_seed' => $orderSeed, 'started_at' => CarbonImmutable::now()->toIso8601String()]);
    }

    public function advance(string $scenario): void
    {
        if ($state = $this->state()) {
            $this->write(['scenario' => $scenario] + $state);
        }
    }

    public function stop(): void
    {
        if (! @unlink($this->path()) && is_file($this->path())) {
            throw new RuntimeException("Could not remove the feed file {$this->path()}.");
        }
    }

    /** Written aside and renamed, so a reader never sees half a file. */
    private function write(array $state): void
    {
        File::ensureDirectoryExists(dirname($this->path()));
        $temp = $this->path().'.'.getmypid().'.tmp';

        if (file_put_contents($temp, json_encode($state)) === false || ! rename($temp, $this->path())) {
            @unlink($temp);

            throw new RuntimeException("Could not write the feed file {$this->path()}.");
        }
    }

    private function path(): string
    {
        return config('study.feed_file');
    }
}

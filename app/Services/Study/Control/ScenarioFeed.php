<?php

namespace App\Services\Study\Control;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\File;
use RuntimeException;

/**
 * Thesis study, see docs/study.md.
 *
 * Whether the study is fed scenario by scenario, and which scenario is queued now: a file,
 * storage/app/study/feed.json by default, for the same reason as the pause flag (cache:clear
 * must not end a feed). study:queue --by-scenario starts it, study:feed advances it.
 */
class ScenarioFeed
{
    /** @return array{wave: int, scenario: string, order_seed: string|null, started_at: string}|null wave is the StudyWave id */
    public function state(): ?array
    {
        $state = json_decode((string) @file_get_contents($this->path()), true);

        return is_array($state) ? $state : null;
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

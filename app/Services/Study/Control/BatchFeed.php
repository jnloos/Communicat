<?php

namespace App\Services\Study\Control;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Thesis study, see docs/study.md.
 *
 * Whether the study is fed batch by batch, and which batch is queued now: a file,
 * storage/app/study/feed.json by default, so that cache:clear
 * does not end a feed. No lock: start, advance and stop racing is not guarded (hand commands and
 * a one-minute tick; the last write wins). study:queue {study} starts it, study:feed advances it.
 */
class BatchFeed
{
    /**
     * study is the study tag; batches is the selection the feed is restricted to, null for every batch.
     *
     * @return array{study: string, batch: string, batches: list<string>|null, order_seed: string|null, started_at: string}|null
     */
    public function state(): ?array
    {
        // false: no file (also one stop() removed a moment ago); null: not JSON.
        $state = rescue(fn () => File::json($this->path()), false, report: false);

        if ($state === false) {
            return null;
        }

        // A file written before batches existed names the batch `scenario`.
        $state['batch'] ??= $state['scenario'] ?? null;
        unset($state['scenario']);

        if (! is_string($state['study'] ?? null) || ! is_string($state['batch'])) {
            Log::warning("Study feed: {$this->path()} is corrupt; treated as no feed.");

            return null;
        }

        $state['batches'] ??= null;

        return $state;
    }

    /** @param  list<string>|null  $batches  the batches to feed, null for every batch of the study */
    public function start(string $study, string $batch, ?string $orderSeed, ?array $batches = null): void
    {
        $this->write(['study' => $study, 'batch' => $batch, 'batches' => $batches, 'order_seed' => $orderSeed, 'started_at' => CarbonImmutable::now()->toIso8601String()]);
    }

    public function advance(string $batch): void
    {
        if ($state = $this->state()) {
            $this->write(['batch' => $batch] + $state);
        }
    }

    public function stop(): void
    {
        if (! File::delete($this->path()) && File::exists($this->path())) {
            throw new RuntimeException("Could not remove the feed file {$this->path()}.");
        }
    }

    /**
     * Ends the feed on a person's order (study:feed --stop, dashboard); the tick ends a finished feed with stop().
     *
     * @return bool whether a feed was active
     */
    public function stopByHand(): bool
    {
        if ($this->state() === null) {
            return false;
        }

        $this->stop();
        ManualEvent::record('manual_feed_stopped');

        return true;
    }

    /** File::replace writes aside and renames, so a reader never sees half a file. */
    private function write(array $state): void
    {
        File::ensureDirectoryExists(dirname($this->path()));
        File::replace($this->path(), json_encode($state));
    }

    private function path(): string
    {
        return config('study.feed_file');
    }
}

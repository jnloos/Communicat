<?php

namespace App\Services\Study\Progress;

use App\Models\StudyEvent;
use App\Services\Study\Control\PauseFlag;
use App\Services\Study\Control\PauseState;
use App\Services\Study\Watch\WorkerHeartbeat;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use App\Services\Study\Backup\StudyBackup;
use Illuminate\Support\Facades\Cache;

/**
 * Thesis study, see docs/study.md.
 *
 * Everything the dashboard, the watcher and /status show, read once: StudyProgress's report
 * plus pause, worker signal and latest events. The one source for all three, so none of them
 * builds its own standstill rule. Operations only, like StudyProgress: no share, no effect.
 */
final readonly class StudySnapshot
{
    private const EVENTS_SHOWN = 10;

    /** @param Collection<int, StudyEvent> $recentEvents */
    public function __construct(
        public array $progress,
        public ?PauseState $pause,
        public ?CarbonImmutable $workerSeenAt,
        public Collection $recentEvents,
        public ?int $wave = null,
        public ?int $freeBytes = null,
        public ?int $dbBytes = null,
        /** @var array{at: int, path: string, bytes: int}|null StudyBackup's last successful copy */
        public ?array $backup = null,
        /** @var array{at: int, ok: bool, violations: list<array>, warnings: list<array>}|null study:verify's last result */
        public ?array $verify = null,
    ) {}

    public static function read(?int $wave = null): self
    {
        $seen = Cache::get(WorkerHeartbeat::CACHE_KEY);

        return new self(
            app(StudyProgress::class)->read($wave),
            app(PauseFlag::class)->state(),
            $seen === null ? null : CarbonImmutable::createFromTimestamp($seen),
            StudyEvent::orderByDesc('id')->limit(self::EVENTS_SHOWN)->get(),
            $wave,
            app(HostSize::class)->freeBytes(),
            // information_schema is costly and only refreshed by MySQL now and then anyway.
            Cache::remember('study.db_bytes', 300, fn () => app(HostSize::class)->dbBytes()),
            Cache::get('study.backup.last') ?? StudyBackup::newestOnDisk(),
            Cache::get('study.verify.last'),
        );
    }

    public function hasCells(): bool
    {
        return $this->progress['missing'] === [];
    }

    public function remaining(): int
    {
        return $this->progress['remaining'] ?? 0;
    }

    /** StudyProgress's rule, not a second one. */
    public function standstill(): bool
    {
        return $this->progress['stale'] ?? false;
    }

    public function finished(): bool
    {
        $totals = $this->progress['totals'] ?? ['total' => 0, 'done' => 0];

        return $totals['total'] > 0 && $totals['done'] === $totals['total'];
    }

    public function diskLow(): bool
    {
        return $this->freeBytes !== null && $this->freeBytes < config('study.watch.min_free_gb') * 1024 ** 3;
    }

    /** No successful backup for too long while runs remain (none recorded counts as too long; a limit of 0 turns the check off). */
    public function backupStale(): bool
    {
        return config('study.watch.backup_max_age_hours') > 0
            && $this->remaining() > 0
            && ($this->backup === null || now()->timestamp - $this->backup['at'] > config('study.watch.backup_max_age_hours') * 3600);
    }

    /** No signal from a study worker for as long as a turn may stay missing, while runs are open. */
    public function workerSilent(): bool
    {
        return $this->remaining() > 0
            && ($this->workerSeenAt === null || $this->workerSeenAt->diffInMinutes(now(), true) > config('study.stale_after_minutes'));
    }
}

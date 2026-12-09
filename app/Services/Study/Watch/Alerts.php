<?php

namespace App\Services\Study\Watch;

use App\Models\Project;
use App\Services\Study\Control\PauseFlag;
use App\Services\Study\Control\PauseSource;
use App\Services\Study\Control\PauseState;
use App\Services\Study\Control\RunHealth;
use App\Services\Study\Progress\HostSize;
use App\Services\Study\Progress\StatusText;
use App\Services\Study\Progress\StudySnapshot;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/** The texts of the alerts, in one place: the watcher and the halt listener must say the same. */
class Alerts
{
    public function __construct(private readonly StatusText $statusText, private readonly PauseFlag $pause) {}

    /** Fresh signal and an old turn means the jobs run and fail; an old signal means the workers are dead. */
    public function standstill(StudySnapshot $snapshot): Alert
    {
        $lastTurn = $snapshot->progress['lastTurnAt'] ?? null;
        $signalFresh = $snapshot->workerSeenAt !== null && ! $snapshot->workerSilent();

        return new Alert('standstill', AlertLevel::Crit,
            __('study.watch.standstill.title', ['ago' => $lastTurn === null ? __('study.watch.never') : Carbon::parse($lastTurn)->diffForHumans(syntax: Carbon::DIFF_ABSOLUTE)]),
            __('study.watch.standstill.signal', ['ago' => $this->ago($snapshot->workerSeenAt)]).' '
                .__($signalFresh ? 'study.watch.standstill.alive' : 'study.watch.standstill.dead'));
    }

    public function paused(PauseState $state): Alert
    {
        return new Alert('paused', $state->source === PauseSource::Manual ? AlertLevel::Info : AlertLevel::Crit,
            __('study.watch.paused.title', ['source' => $this->statusText->source($state)]),
            __('study.watch.paused.body', ['since' => $state->since->format('H:i'), 'reason' => $state->reason, 'signal' => $state->signal]));
    }

    public function waveFinished(StudySnapshot $snapshot): Alert
    {
        return new Alert('wave_finished', AlertLevel::Info, __('study.watch.wave_finished.title'),
            __('study.watch.wave_finished.body', ['total' => $snapshot->progress['totals']['total']]));
    }

    public function backupFailed(string $reason): Alert
    {
        return new Alert('backup_failed', AlertLevel::Crit, __('study.watch.backup_failed.title'), __('study.watch.backup_failed.body', ['reason' => $reason]));
    }

    public function diskLow(StudySnapshot $snapshot): Alert
    {
        return new Alert('disk_low', AlertLevel::Crit, __('study.watch.disk_low.title', ['free' => HostSize::human((int) $snapshot->freeBytes)]),
            __('study.watch.disk_low.body', ['min' => config('study.watch.min_free_gb')]));
    }

    public function backupStale(StudySnapshot $snapshot): Alert
    {
        return new Alert('backup_stale', AlertLevel::Warn,
            $snapshot->backup === null
                ? __('study.watch.backup_stale.none')
                : __('study.watch.backup_stale.title', ['ago' => Carbon::createFromTimestamp($snapshot->backup['at'])->diffForHumans(syntax: Carbon::DIFF_ABSOLUTE)]),
            __('study.watch.backup_stale.body', ['hours' => config('study.watch.backup_max_age_hours')]));
    }

    /** @param  list<array{rule: string, message: string, runs: list<int>}>  $findings */
    public function integrity(array $findings): Alert
    {
        return new Alert('integrity', AlertLevel::Crit, __('study.watch.integrity.title', ['count' => count($findings)]), $this->findings($findings).' '.$this->integrityPauseNote());
    }

    /** Paused only counts when the integrity check paused it; a manual pause says nothing about these findings. */
    private function integrityPauseNote(): string
    {
        return $this->pause->state()?->source === PauseSource::Integrity
            ? __('study.watch.integrity.paused')
            : __('study.watch.integrity.not_paused', ['rules' => implode(', ', config('study.verify.pause_rules'))]);
    }

    /** @param  list<array{rule: string, message: string, runs: list<int>}>  $findings */
    public function integrityWarning(array $findings): Alert
    {
        return new Alert('integrity_warning', AlertLevel::Warn, __('study.watch.integrity_warning.title', ['count' => count($findings)]), $this->findings($findings));
    }

    /** One line per finding, kept under Discord's 2000 characters. */
    private function findings(array $findings): string
    {
        return Str::limit(collect($findings)->map(fn (array $finding) => "{$finding['rule']}: {$finding['message']}"
            .($finding['runs'] === [] ? '' : ' (runs '.implode(', ', $finding['runs']).')'))->implode("\n"), 1500, '…');
    }

    public function runParked(Project $project, RunHealth $health, int $seconds): Alert
    {
        return new Alert('run_parked', AlertLevel::Info,
            __('study.watch.run_parked.title', ['id' => $project->id, 'run' => $project->title]),
            __('study.watch.run_parked.body', ['failed' => $health->failedInARow, 'abandoned' => $health->abandonedInARow, 'at' => now()->addSeconds($seconds)->format('H:i')]),
            $project->id);
    }

    public function runGivenUp(Project $project, RunHealth $health): Alert
    {
        return new Alert('run_given_up', AlertLevel::Crit,
            __('study.watch.run_given_up.title', ['id' => $project->id, 'run' => $project->title]),
            __('study.watch.run_given_up.body', ['failed' => $health->failedInARow, 'abandoned' => $health->abandonedInARow]),
            $project->id);
    }

    public function report(StudySnapshot $snapshot): Alert
    {
        return new Alert(Notifier::REPORT, AlertLevel::Info, __('study.watch.report'), $this->statusText->summary($snapshot));
    }

    private function ago(?CarbonInterface $at): string
    {
        return $at === null ? __('study.watch.never') : $at->diffForHumans();
    }
}

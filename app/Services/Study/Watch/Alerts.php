<?php

namespace App\Services\Study\Watch;

use App\Models\Project;
use App\Services\Study\Progress\StudySnapshot;
use App\Support\FileSize;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/** The texts of the alerts, in one place: the watcher and the halt listener must say the same. */
class Alerts
{
    /** Fresh signal and an old turn means the jobs run and fail; an old signal means the workers are dead. */
    public function standstill(StudySnapshot $snapshot): Alert
    {
        $lastTurn = $snapshot->progress['lastTurnAt'] ?? null;
        $signalFresh = $snapshot->workerSeenAt !== null && ! $snapshot->workerSilent();

        return new Alert('standstill', AlertLevel::Crit,
            $lastTurn === null
                ? __('study.watch.standstill.title_never')
                : __('study.watch.standstill.title', ['ago' => Carbon::parse($lastTurn)->diffForHumans(syntax: Carbon::DIFF_ABSOLUTE)]),
            __('study.watch.standstill.signal', ['ago' => $this->ago($snapshot->workerSeenAt)]).' '
                .__($signalFresh ? 'study.watch.standstill.alive' : 'study.watch.standstill.dead'));
    }

    /** @param  string|null  $reason  the circuit breaker's; null when a person paused or the watcher found the pause */
    public function paused(?string $reason = null): Alert
    {
        return new Alert('paused', AlertLevel::Crit, __('study.watch.paused.title'), $reason ?? __('study.watch.paused.body'));
    }

    public function batchDone(string $study, string $batch, string $next, int $runs): Alert
    {
        return new Alert('batch_done', AlertLevel::Info, __('study.watch.batch_done.title', ['study' => $study, 'batch' => $batch]),
            __('study.watch.batch_done.body', ['next' => $next, 'runs' => $runs]));
    }

    public function allDone(StudySnapshot $snapshot): Alert
    {
        return new Alert('all_done', AlertLevel::Info, __('study.watch.all_done.title'),
            __('study.watch.all_done.body', ['total' => $snapshot->progress['totals']['total']]));
    }

    public function diskLow(StudySnapshot $snapshot): Alert
    {
        return new Alert('disk_low', AlertLevel::Crit, __('study.watch.disk_low.title', ['free' => FileSize::human((int) $snapshot->freeBytes)]),
            __('study.watch.disk_low.body', ['min' => config('study.watch.min_free_gb')]));
    }

    public function runGivenUp(Project $project, int $turns): Alert
    {
        return new Alert('run_given_up', AlertLevel::Crit,
            __('study.watch.run_given_up.title', ['id' => $project->id, 'run' => $project->title]),
            __('study.watch.run_given_up.body', ['turns' => $turns]),
            $project->id);
    }

    private function ago(?CarbonInterface $at): string
    {
        return $at === null ? __('study.watch.never') : $at->diffForHumans();
    }
}

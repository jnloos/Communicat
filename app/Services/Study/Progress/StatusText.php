<?php

namespace App\Services\Study\Progress;

use App\Services\Study\Control\PauseSource;
use App\Services\Study\Control\PauseState;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Thesis study, see docs/study.md.
 *
 * The compact text of a snapshot for /status, the report and the mail. Counts, pace and
 * failure classes (never the error text, which may hold paths or keys).
 */
class StatusText
{
    private const MAX_LENGTH = 1800;

    public function summary(StudySnapshot $snapshot): string
    {
        if (! $snapshot->hasCells()) {
            return __('study.watch.status.no_cells', ['categories' => implode(', ', $snapshot->progress['missing'])]);
        }

        $progress = $snapshot->progress;
        $totals = $progress['totals'];

        $lines = [
            '**'.($snapshot->pause === null ? __('study.watch.status.running') : __('study.watch.status.paused', ['since' => $snapshot->pause->since->format('H:i'), 'reason' => $snapshot->pause->reason])).'** · '
                .($snapshot->wave === null ? __('study.progress.all_waves') : __('study.progress.wave').' '.($progress['waves'][$snapshot->wave] ?? $snapshot->wave)),
            __('study.watch.status.done', ['done' => $totals['done'], 'total' => $totals['total'], 'started' => $totals['started'], 'open' => $totals['open'], 'given_up' => $totals['given_up']]),
            __('study.watch.status.pace', [
                'turns' => $progress['turnsPerHour'],
                'hours' => $progress['hoursLeft'] === null ? '–' : number_format($progress['hoursLeft'], 1),
                'last' => $this->ago($progress['lastTurnAt'] === null ? null : Carbon::parse($progress['lastTurnAt'])),
                'worker' => $this->ago($snapshot->workerSeenAt),
                'queued' => $progress['queued'],
            ]),
            ...$this->current($progress['current']),
            ...$this->tokens($progress['tokens']),
            ...$this->host($snapshot),
            $this->integrity($snapshot->verify),
            ...$this->pipelines($progress['grids']),
            ...$this->disruptions($progress['disruptions']),
            ...$this->givenUp($progress['failedJobs']),
        ];

        return Str::limit(implode("\n", $lines), self::MAX_LENGTH, '…');
    }

    public function source(PauseState $state): string
    {
        return match ($state->source) {
            PauseSource::Breaker => __('study.watch.source.breaker'),
            PauseSource::Manual => __('study.watch.source.manual'),
            PauseSource::Integrity => __('study.watch.source.integrity'),
            null => __('study.watch.source.unknown'),
        };
    }

    /** @return list<string> "#id spoken/budget" per run, the most recently active first */
    private function current(array $current): array
    {
        return $current === [] ? [] : [__('study.watch.status.current').': '.collect($current)->map(fn ($run) => "#{$run['id']} {$run['spoken']}/{$run['budget']}")->implode(', ')];
    }

    /** @return list<string> */
    private function tokens(array $tokens): array
    {
        return [__('study.watch.status.tokens', ['in' => self::millions($tokens['in']), 'out' => self::millions($tokens['out'])])
            .($tokens['cost'] === null ? '' : ' · '.__('study.watch.status.cost', ['cost' => ($tokens['costPartial'] ? '≥ ' : '').'$'.number_format($tokens['cost'], 2, '.', '')]))];
    }

    /** @return list<string> free disk, database size and the last backup */
    private function host(StudySnapshot $snapshot): array
    {
        return [__('study.watch.status.host', [
            'free' => $snapshot->freeBytes === null ? '–' : HostSize::human($snapshot->freeBytes),
            'db' => $snapshot->dbBytes === null ? '–' : HostSize::human($snapshot->dbBytes),
            'backup' => $snapshot->backup === null ? '–' : Carbon::createFromTimestamp($snapshot->backup['at'])->diffForHumans().' ('.HostSize::human($snapshot->backup['bytes']).')',
        ])];
    }

    /** Counts and rule keys only. */
    private function integrity(?array $verify): string
    {
        if ($verify === null) {
            return __('study.watch.status.integrity_never');
        }

        $rules = collect([...$verify['violations'], ...$verify['warnings']])->pluck('rule')->unique()->implode(', ');

        return __('study.watch.status.integrity', [
            'violations' => count($verify['violations']),
            'warnings' => count($verify['warnings']),
            'ago' => Carbon::createFromTimestamp($verify['at'])->diffForHumans(),
        ]).($rules === '' ? '' : " ({$rules})");
    }

    public static function millions(int $tokens): string
    {
        return number_format($tokens / 1_000_000, 1, '.', '').' M';
    }

    /** @return list<string> one "Pipeline: done/total" line each */
    private function pipelines(array $grids): array
    {
        return array_map(function (string $pipeline) use ($grids) {
            $cells = collect($grids[$pipeline])->flatten(1);

            return "{$pipeline}: {$cells->sum('done')}/{$cells->sum('total')}";
        }, array_keys($grids));
    }

    /** @return list<string> the three most frequent classes of the last hour */
    private function disruptions(array $disruptions): array
    {
        $top = array_slice($disruptions, 0, 3, true);

        return $top === [] ? [] : [__('study.watch.status.disruptions').': '.collect($top)->map(fn ($count, $kind) => "{$kind} ×{$count}")->implode(', ')];
    }

    /** @return list<string> the last three: project id and error class, never the message */
    private function givenUp(array $failedJobs): array
    {
        $last = array_slice($failedJobs, 0, 3);

        return $last === [] ? [] : [__('study.watch.status.given_up').': '.collect($last)->map(fn ($job) => '#'.($job['project'] ?? '?').' '.ErrorClass::of($job['reason']))->implode(', ')];
    }

    private function ago(?CarbonInterface $at): string
    {
        return $at === null ? '–' : $at->diffForHumans();
    }
}

<?php

namespace App\Console\Commands\Study;

use App\Services\Study\Control\PauseFlag;
use App\Services\Study\Control\PauseSource;
use App\Services\Study\Verify\IntegrityCheck;
use App\Services\Study\Watch\AlertBook;
use App\Services\Study\Watch\Alerts;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Thesis study, see docs/study.md.
 *
 * Checks the integrity of the newest study (IntegrityCheck), keeps the result in the cache for the
 * dashboard and the status text, raises or clears the `integrity` and `integrity_warning` alerts, and
 * pauses the study on a new hard violation. It never resumes: a person does, after the cause is fixed.
 * A violation already reported by the last check does not pause again, so a person can resume
 * deliberately despite a finding that cannot be undone (e.g. runs started from a dirty checkout).
 */
class VerifyStudy extends Command
{
    public const CACHE_KEY = 'study.verify.last';

    protected $signature = 'study:verify
        {--study= : The study named in the manifest; default the newest}
        {--fresh : Plan every wave again now instead of reusing the last hourly plan check}';

    protected $description = 'Check the study for integrity violations; exit FAILURE on a hard one and pause the study.';

    public function handle(IntegrityCheck $check, AlertBook $book, Alerts $alerts, PauseFlag $pause): int
    {
        $result = $check->run($this->option('study') ?: null, (bool) $this->option('fresh'));
        $known = array_map(self::key(...), Cache::get(self::CACHE_KEY)['violations'] ?? []);

        Cache::forever(self::CACHE_KEY, $result);

        $book->sync('integrity', ! $result['ok'], fn () => $alerts->integrity($result['violations']));
        $book->sync('integrity_warning', $result['warnings'] !== [], fn () => $alerts->integrityWarning($result['warnings']));

        foreach (['violations' => 'error', 'warnings' => 'warn'] as $kind => $level) {
            foreach ($result[$kind] as $finding) {
                $this->{$level}("{$finding['rule']}: {$finding['message']} [runs ".implode(', ', $finding['runs']).']');
            }
        }

        if ($result['ok']) {
            $this->info('No violations.');

            return self::SUCCESS;
        }

        $new = array_values(array_filter($result['violations'], fn (array $finding) => ! in_array(self::key($finding), $known, true)));
        if ($new !== []) {
            $this->pauseStudy($pause, $new);
        }

        return self::FAILURE;
    }

    /** @param  array{rule: string, message: string, runs: list<int>}  $finding */
    private static function key(array $finding): string
    {
        return $finding['rule'].'|'.$finding['message'].'|'.implode(',', $finding['runs']);
    }

    /** @param  list<array{rule: string, message: string, runs: list<int>}>  $violations */
    private function pauseStudy(PauseFlag $pause, array $violations): void
    {
        $rules = implode(', ', array_unique(array_column($violations, 'rule')));

        try {
            $pause->pause("integrity: {$rules}", 'integrity', PauseSource::Integrity);
        } catch (RuntimeException $e) {
            // The alert has gone out and the exit code says it; a pause file that cannot be written must not hide the finding.
            Log::error('study:verify could not pause the study: '.$e->getMessage());
            $this->error($e->getMessage());
        }
    }
}

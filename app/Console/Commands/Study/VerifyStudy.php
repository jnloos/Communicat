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
 * pauses the study on a new hard violation of a data error (config study.verify.pause_rules: duplicate_turn and
 * overrun). The other hard rules (plan, provenance, foreign_speaker) alert and show on the panel but never pause.
 * It never resumes: a person does, after the cause is fixed.
 *
 * What is "new" (cache KNOWN_KEY:study): per evidence key of IntegrityCheck (a rule, or a wave's provenance aspect)
 * the run ids, or provenance values, already reported. A violation is new only when it brings an id or value
 * not known for its key, so a changing message, a growing or capped run list or a flipped majority is not news.
 * Known state only grows while a key keeps failing and is dropped once it passes. A violation of a pausing rule
 * becomes known only after the pause succeeded or the study is already paused by integrity: if the pause fails (a
 * write error, a manual pause already active) the next run tries again. A violation of any other rule has no pause
 * to wait for and is known at once. So a person can resume deliberately despite a finding
 * that cannot be undone (e.g. runs started from a dirty checkout) and it does not pause again.
 */
class VerifyStudy extends Command
{
    public const CACHE_KEY = 'study.verify.last';

    public const KNOWN_KEY = 'study.verify.known';

    protected $signature = 'study:verify
        {--study= : The study named in the manifest; default the newest}
        {--fresh : Plan every wave again now instead of reusing the last hourly plan check}';

    protected $description = 'Check the study for integrity violations; exit FAILURE on a hard one and pause the study on a data error.';

    public function handle(IntegrityCheck $check, AlertBook $book, Alerts $alerts, PauseFlag $pause): int
    {
        $result = $check->run($this->option('study') ?: null, (bool) $this->option('fresh'));
        $evidence = $check->evidence();
        $knownKey = self::KNOWN_KEY.':'.$check->study();

        Cache::forever(self::CACHE_KEY, $result);

        // A key that passes again is forgotten.
        $known = array_intersect_key(Cache::get($knownKey, []), $evidence);
        $new = array_keys(array_filter($evidence, fn (array $items, string $key) => array_diff($items, $known[$key] ?? []) !== [], ARRAY_FILTER_USE_BOTH));
        $pausing = array_values(array_filter($new, fn (string $key) => in_array(explode(':', $key)[0], config('study.verify.pause_rules'), true)));
        $paused = $pausing !== [] && $this->pauseStudy($pause, $pausing);

        foreach ($evidence as $key => $items) {
            if ($paused || ! in_array($key, $pausing, true)) {
                $known[$key] = array_values(array_unique([...($known[$key] ?? []), ...$items]));
            }
        }
        Cache::forever($knownKey, $known);

        // After the pause: the alert text says whether the study is paused.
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

        return self::FAILURE;
    }

    /**
     * @param  list<string>  $keys  evidence keys of the new violations of pausing rules
     * @return bool whether the study is now paused by the integrity check
     */
    private function pauseStudy(PauseFlag $pause, array $keys): bool
    {
        $rules = implode(', ', array_unique(array_map(fn (string $key) => explode(':', $key)[0], $keys)));

        try {
            // false: a pause is already active; it only counts when it is ours, a manual one may be resumed before the next check.
            return $pause->pause("integrity: {$rules}", 'integrity', PauseSource::Integrity) || $pause->state()?->source === PauseSource::Integrity;
        } catch (RuntimeException $e) {
            // The alert goes out and the exit code says it; a pause file that cannot be written must not hide the finding.
            Log::error('study:verify could not pause the study: '.$e->getMessage());
            $this->error($e->getMessage());

            return false;
        }
    }
}

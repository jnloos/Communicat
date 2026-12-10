<?php

namespace App\Console\Commands\Study;

use App\Services\Study\Verify\IntegrityCheck;
use Illuminate\Console\Command;

/**
 * Thesis study, see docs/study.md.
 *
 * Checks the integrity of the newest study (IntegrityCheck) and prints every violation. Run it by hand,
 * e.g. after each scenario and before the export.
 */
class VerifyStudy extends Command
{
    protected $signature = 'study:verify {--study= : The study named in the manifest; default the newest}';

    protected $description = 'Check the study for integrity violations; exit FAILURE on any.';

    public function handle(IntegrityCheck $check): int
    {
        $violations = $check->run($this->option('study') ?: null);

        foreach ($violations as $finding) {
            $this->error(IntegrityCheck::line($finding));
        }

        if ($violations === []) {
            $this->info('No violations.');

            return self::SUCCESS;
        }

        return self::FAILURE;
    }
}

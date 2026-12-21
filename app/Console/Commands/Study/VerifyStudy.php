<?php

namespace App\Console\Commands\Study;

use App\Services\Study\Verify\IntegrityCheck;
use Illuminate\Console\Command;

/**
 * Prints every integrity violation of a study (IntegrityCheck); run after each batch and before export.
 */
class VerifyStudy extends Command
{
    protected $signature = 'study:verify {--study= : A study name (its study tag); default the newest}';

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

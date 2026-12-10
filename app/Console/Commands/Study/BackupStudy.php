<?php

namespace App\Console\Commands\Study;

use App\Services\Study\Backup\BackupFailed;
use App\Services\Study\Backup\StudyBackup;
use App\Services\Study\Watch\Alerts;
use App\Services\Study\Watch\Notifier;
use Illuminate\Console\Command;

/** The hourly backup (scheduler). Silent on success; a failure is an alert, because a backup nobody notices failing is none. */
class BackupStudy extends Command
{
    protected $signature = 'study:backup';

    protected $description = 'Copy the study database (sqlite or mysql) and keep the newest copies.';

    public function handle(StudyBackup $backup, Notifier $notifier, Alerts $alerts): int
    {
        try {
            $result = $backup->run();
        } catch (BackupFailed $e) {
            $this->error('Backup failed: '.$e->getMessage());
            $notifier->send($alerts->backupFailed($e->getMessage()));

            return self::FAILURE;
        }

        $this->info("Backup {$result['path']} ({$result['bytes']} bytes)");

        return self::SUCCESS;
    }
}

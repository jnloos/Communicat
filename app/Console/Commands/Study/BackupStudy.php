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

    protected $description = 'Copy the study database (sqlite or mysql), test the copy and keep the newest ones.';

    public function handle(StudyBackup $backup, Notifier $notifier, Alerts $alerts): int
    {
        try {
            $result = $backup->run();
        } catch (BackupFailed $e) {
            $this->error('Backup failed: '.$e->getMessage());
            $notifier->send($alerts->backupFailed($e->getMessage()), mail: true);

            return self::FAILURE;
        }

        $counts = $result['counts']
            ? collect($result['counts'])->map(fn (int $n, string $table) => "{$table}={$n}")->implode(' ')
            : 'tables='.implode(',', $result['tables']);
        $this->info("Backup {$result['path']} ({$result['bytes']} bytes) {$counts}");

        return self::SUCCESS;
    }
}

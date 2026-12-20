<?php

namespace App\Console\Commands;

use App\Notifications\BackupFailedNotification;
use App\Services\Backup\BackupFailed;
use App\Services\Backup\DatabaseBackup;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Throwable;

/** The scheduled backup. A failure goes to the log and Discord, because a backup nobody notices failing is none. */
class RunBackup extends Command
{
    protected $signature = 'backup:run';

    protected $description = 'Copy the database (sqlite or mysql) and keep the newest copies.';

    public function handle(DatabaseBackup $backup): int
    {
        try {
            $result = $backup->run();
        } catch (BackupFailed $e) {
            $this->error('Backup failed: '.$e->getMessage());
            Log::error('Backup failed: '.$e->getMessage());
            $this->notifyDiscord($e->getMessage());

            return self::FAILURE;
        }

        $this->info("Backup {$result['path']} ({$result['bytes']} bytes)");

        return self::SUCCESS;
    }

    private function notifyDiscord(string $reason): void
    {
        $url = config('services.discord.webhook_url');
        if (! $url) {
            return;
        }

        try {
            Notification::route('discord', $url)->notify(new BackupFailedNotification($reason));
        } catch (Throwable $e) {
            // The class only: the message of an HTTP error carries the webhook URL, a secret.
            Log::warning('Backup failure could not be sent to Discord: '.$e::class);
        }
    }
}

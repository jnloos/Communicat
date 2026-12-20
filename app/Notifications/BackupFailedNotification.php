<?php

namespace App\Notifications;

use App\Notifications\Channels\DiscordChannel;
use Illuminate\Notifications\Notification;

/** A failed backup, sent to the Discord channel (docs/backup.md). */
class BackupFailedNotification extends Notification
{
    public function __construct(public readonly string $reason) {}

    public function via(object $notifiable): array
    {
        return [DiscordChannel::class];
    }

    public function toDiscord(object $notifiable): string
    {
        return '**'.__('backup.failed.title').'** ('.config('app.name').")\n{$this->reason}";
    }
}

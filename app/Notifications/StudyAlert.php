<?php

namespace App\Notifications;

use App\Notifications\Channels\DiscordChannel;
use App\Services\Study\Watch\Alert;
use Illuminate\Notifications\Notification;

/** Thesis study, see docs/study.md. One monitoring message, sent to the study's Discord channel. */
class StudyAlert extends Notification
{
    public function __construct(public readonly Alert $alert) {}

    public function via(object $notifiable): array
    {
        return [DiscordChannel::class];
    }

    public function toDiscord(object $notifiable): string
    {
        return "**{$this->alert->title}**".($this->alert->body === '' ? '' : "\n{$this->alert->body}");
    }
}

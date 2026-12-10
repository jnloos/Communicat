<?php

namespace App\Notifications\Channels;

use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Http;

/**
 * Discord over a channel webhook (no bot, no library): route 'discord' is the webhook URL, which carries its own
 * secret. The notification gives the text with toDiscord(); Discord takes at most 2000 characters.
 */
class DiscordChannel
{
    public function send(object $notifiable, Notification $notification): void
    {
        Http::timeout(5)->post($notifiable->routeNotificationFor('discord', $notification), [
            'content' => mb_substr($notification->toDiscord($notifiable), 0, 2000),
            'allowed_mentions' => ['parse' => []],
        ])->throw();
    }
}

<?php

namespace App\Services\Study\Watch;

use App\Models\StudyEvent;
use App\Notifications\StudyAlert;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Throwable;

/**
 * The way of a message out: study_events first (so the dashboard has it whatever happens), then Discord when
 * DISCORD_WEBHOOK_URL is set. Each fails alone: it is logged and stops neither the other nor the checks that called.
 */
class Notifier
{
    public function send(Alert $alert): void
    {
        $this->attempt(fn () => StudyEvent::create(['kind' => $alert->kind, 'level' => $alert->level->value, 'message' => $alert->text(), 'project_id' => $alert->projectId]));

        if ($url = config('services.discord.webhook_url')) {
            $this->attempt(fn () => Notification::route('discord', $url)->notify(new StudyAlert($alert)));
        }
    }

    private function attempt(callable $send): void
    {
        try {
            $send();
        } catch (Throwable $e) {
            // The class only: the message of a failed request carries the webhook URL, a secret.
            Log::warning('Study alert failed: '.$e::class);
        }
    }
}

<?php

namespace App\Services\Discord;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

/**
 * Discord over a channel webhook: no bot, no gateway, no library. The webhook URL carries its own secret.
 */
class DiscordClient
{
    private const MAX_CONTENT = 2000;

    private const MAX_WAIT_SECONDS = 10;

    public function configured(): bool
    {
        return (bool) config('study.discord.webhook_url');
    }

    public function post(string $content): void
    {
        $body = ['content' => mb_substr($content, 0, self::MAX_CONTENT), 'allowed_mentions' => ['parse' => []]];
        $response = $this->request($body);
        // One retry after a short rate limit; a long one or a second one is not worth waiting for.
        if ($response->status() === 429) {
            $wait = (float) $response->json('retry_after', self::MAX_WAIT_SECONDS + 1);
            if ($wait > self::MAX_WAIT_SECONDS) {
                throw new DiscordUnavailable("Discord rate limit: retry after {$wait} s");
            }
            Sleep::for($wait)->seconds();
            $response = $this->request($body);
        }
        if (in_array($response->status(), [401, 403, 404], true)) {
            throw new DiscordRejected($response->status());
        }
        if ($response->failed()) {
            throw new DiscordUnavailable("Discord answered {$response->status()}");
        }
    }

    private function request(array $body): Response
    {
        return Http::asJson()->timeout(5)->connectTimeout(3)->post(config('study.discord.webhook_url'), $body);
    }
}

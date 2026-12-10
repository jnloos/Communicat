<?php

namespace Tests\Feature\Study\Watch;

use App\Models\StudyEvent;
use App\Services\Study\Watch\Alert;
use App\Services\Study\Watch\AlertLevel;
use App\Services\Study\Watch\Notifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class NotifierTest extends TestCase
{
    use RefreshDatabase;

    private const WEBHOOK = 'https://discord.com/api/webhooks/1/secret';

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        config(['study.discord.webhook_url' => self::WEBHOOK]);
    }

    public function test_it_writes_the_event_and_posts_to_the_webhook(): void
    {
        Http::fake(['discord.com/*' => Http::response([], 204)]);

        app(Notifier::class)->send(new Alert('standstill', AlertLevel::Crit, 'Stillstand', 'Worker tot'));

        $this->assertSame("Stillstand\nWorker tot", StudyEvent::sole()->message);
        Http::assertSent(fn (Request $request) => $request->url() === self::WEBHOOK
            && $request['content'] === "**Stillstand**\nWorker tot"
            && $request['allowed_mentions'] === ['parse' => []]);
    }

    public function test_a_failing_event_write_does_not_stop_discord(): void
    {
        Http::fake(['discord.com/*' => Http::response([], 204)]);
        Log::spy();
        Schema::drop('study_events');

        $this->notify();

        Http::assertSentCount(1);
        Log::shouldHaveReceived('warning')->once();
    }

    /** The log gets the exception class only: the message of a failed request carries the secret URL. */
    public function test_a_failing_discord_keeps_the_event_and_logs_no_url(): void
    {
        Http::fake(['discord.com/*' => Http::response([], 500)]);
        Log::spy();

        $this->notify();

        $this->assertSame(1, StudyEvent::where('kind', 'standstill')->count());
        Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message) => ! str_contains($message, 'secret'));
    }

    public function test_without_a_webhook_only_the_event_is_written(): void
    {
        config(['study.discord.webhook_url' => null]);

        $this->notify();

        $this->assertSame(1, StudyEvent::count());
        Http::assertNothingSent();
    }

    public function test_a_long_text_is_cut_to_discords_limit(): void
    {
        Http::fake(['discord.com/*' => Http::response([], 204)]);

        app(Notifier::class)->send(new Alert('backup_failed', AlertLevel::Crit, 'Backup', str_repeat('x', 3000)));

        Http::assertSent(fn (Request $request) => mb_strlen($request['content']) === 2000);
    }

    private function notify(): void
    {
        app(Notifier::class)->send(new Alert('standstill', AlertLevel::Crit, 'Stillstand'));
    }
}

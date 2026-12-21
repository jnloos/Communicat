<?php

namespace Tests\Feature\Study;

use App\Jobs\RunStudyProject;
use App\Services\Study\Control\PauseFlag;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Pins that Worker::daemon takes no job from a queue paused with Queue::pause. It runs with
 * --stop-when-empty, because --once never fires Looping.
 */
class LoopingHookTest extends TestCase
{
    use RefreshDatabase;
    use UsesTemporaryPauseFile;

    protected function setUp(): void
    {
        parent::setUp();

        config(['queue.connections.other' => ['driver' => 'database', 'table' => 'jobs', 'queue' => 'other', 'retry_after' => 90]]);
        LoopingProbe::$ran = 0;
    }

    public function test_a_paused_study_worker_takes_no_job(): void
    {
        app(PauseFlag::class)->pause();
        LoopingProbe::dispatch()->onConnection(RunStudyProject::CONNECTION)->onQueue(RunStudyProject::CONNECTION);

        $this->work(RunStudyProject::CONNECTION);

        $this->assertSame(0, LoopingProbe::$ran);
        $this->assertSame(1, DB::table('jobs')->whereNull('reserved_at')->count());
    }

    public function test_an_unpaused_study_worker_takes_the_job(): void
    {
        LoopingProbe::dispatch()->onConnection(RunStudyProject::CONNECTION)->onQueue(RunStudyProject::CONNECTION);

        $this->work(RunStudyProject::CONNECTION);

        $this->assertSame(1, LoopingProbe::$ran);
    }

    public function test_the_pause_leaves_other_connections_alone(): void
    {
        app(PauseFlag::class)->pause();
        LoopingProbe::dispatch()->onConnection('other')->onQueue('other');

        $this->work('other');

        $this->assertSame(1, LoopingProbe::$ran);
    }

    private function work(string $connection): void
    {
        $this->artisan('queue:work', ['connection' => $connection, '--queue' => $connection, '--stop-when-empty' => true, '--sleep' => '0.01'])
            ->assertSuccessful();
    }
}

<?php

namespace App\Providers;

use App\Jobs\RunStudyProject;
use App\Livewire\Study\ProgressPage;
use App\Services\Study\Control\BreakerStreak;
use App\Services\Study\Control\BreakerTripped;
use App\Services\Study\Control\CircuitBreaker;
use App\Services\Study\Control\PauseFlag;
use App\Services\Study\Smoke\FakeLlm;
use App\Services\Study\Watch\AnnounceHalt;
use App\Services\Study\Watch\WorkerHeartbeat;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Queue\Events\Looping;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Laravel\Pail\Files;
use Livewire\Livewire;

/**
 * Thesis study (docs/study.md): registers what Laravel does not discover.
 * Always the `study` connection and worker hooks; with STUDY_MODE on, the pages and alert listener.
 */
class StudyServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Always registered, even with the module off: jobs already in the table
        // name this connection and would fail without it.
        if (! $this->app->configurationIsCached()) {
            config(['queue.connections.study' => config('study.queue')]);
        }

        $this->app->singleton(BreakerStreak::class);
        $this->app->singleton(PauseFlag::class);
        $this->app->singleton(CircuitBreaker::class);
        // One instance per process: it remembers when it last wrote.
        $this->app->singleton(WorkerHeartbeat::class);
    }

    /**
     * Study workers get an empty Pail directory: concurrent workers race on Pail's
     * non-atomic unlink, and its warning fails the turn.
     */
    public function silencePail(): void
    {
        $argv = $_SERVER['argv'] ?? [];

        if (class_exists(Files::class) && ($argv[1] ?? null) === 'queue:work' && in_array(RunStudyProject::CONNECTION, $argv, true)) {
            $this->app->singleton(Files::class, fn () => new Files(storage_path('framework/no-pail')));
        }
    }

    public function boot(): void
    {
        // Always, like the connection: workers outlive the switch.
        Event::listen(Looping::class, [WorkerHeartbeat::class, 'handle']);

        $this->silencePail();

        // Every process (web, workers, commands) arms it itself: a fake lives in one process only.
        if (config('study.fake_llm')) {
            FakeLlm::arm();
        }

        if (! config('study.enabled')) {
            return;
        }

        Livewire::component('study.progress-page', ProgressPage::class);

        Route::middleware(['web', 'auth', 'verified', 'can:admin'])
            ->prefix('study')
            ->name('study.')
            ->group(base_path('routes/study.php'));

        Event::listen(BreakerTripped::class, [AnnounceHalt::class, 'handle']);

        // Study monitoring (docs/study.md): scheduled only while STUDY_MODE is on.
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule) {
            $schedule->command('study:watch')->everyMinute()->withoutOverlapping(5);
            $schedule->command('study:feed')->everyMinute()->withoutOverlapping(5);
        });
    }
}

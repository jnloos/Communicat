<?php

namespace App\Console\Commands\Study;

use App\Models\StudyEvent;
use App\Models\StudyWave;
use App\Services\Study\Control\OpenScenarios;
use App\Services\Study\Control\PauseFlag;
use App\Services\Study\Control\QueuedRuns;
use App\Services\Study\Control\ScenarioFeed;
use Illuminate\Console\Command;

/**
 * The scenario feed's tick (scheduler, every minute): when no run of the current scenario has a
 * job row a worker can take or has taken, queue the next scenario with open runs. Parked runs wait
 * as delayed rows and do not hold the next scenario back. Quiet: a study_events line, no Discord.
 */
class FeedStudy extends Command
{
    protected $signature = 'study:feed
        {--stop : End the feed by hand}
        {--status : Print the feed state}';

    protected $description = 'Queue the next scenario when the current one is done (see study:queue --by-scenario).';

    public function handle(ScenarioFeed $feed, PauseFlag $pause, OpenScenarios $scenarios, QueuedRuns $queuedRuns): int
    {
        $state = $feed->state();

        if ($this->option('stop')) {
            $feed->stop();
            $this->info($state === null ? 'No feed was active.' : 'Feed stopped; the queued runs go on.');

            return self::SUCCESS;
        }

        if ($this->option('status')) {
            $this->line($state === null ? 'No feed active.' : "Feed on wave {$state['wave']}, scenario {$state['scenario']}, order seed ".($state['order_seed'] ?? 'none').", started {$state['started_at']}.");

            return self::SUCCESS;
        }

        if ($state === null || $pause->active()) {
            return self::SUCCESS;
        }

        $wave = StudyWave::find($state['wave']);

        if ($wave === null) {
            $this->error("Wave {$state['wave']} of the feed no longer exists; use study:feed --stop.");

            return self::FAILURE;
        }

        if (array_intersect_key($queuedRuns->active(), array_flip($scenarios->runs($wave, $state['scenario']))) !== []) {
            return self::SUCCESS;
        }

        $next = $scenarios->next($wave, $state['scenario']);

        if ($next === null) {
            $feed->stop();
            $this->record('feed_done', "Feed done: wave {$wave->number} has no open runs after scenario {$state['scenario']}.");

            return self::SUCCESS;
        }

        [$scenario, $ids] = $next;
        $options = $state['order_seed'] === null ? [] : ['--order-seed' => $state['order_seed']];
        $this->callSilently('study:queue', ['projects' => $ids] + $options);
        $feed->advance($scenario);
        $this->record('feed_scenario', "Feed: scenario {$state['scenario']} done, queued scenario {$scenario} of wave {$wave->number} (".count($ids).' open runs).');

        return self::SUCCESS;
    }

    private function record(string $kind, string $message): void
    {
        StudyEvent::create(['kind' => $kind, 'level' => 'info', 'message' => $message]);
    }
}

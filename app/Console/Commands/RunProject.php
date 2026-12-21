<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\ResolvesProject;
use App\Discussion\Metrics\SpokenTurns;
use App\Discussion\TurnRunner;
use App\Models\Project;
use Illuminate\Console\Command;
use Throwable;

/**
 * Drives one project headlessly through TurnRunner, without GenerationLoop or ReadingPause (UI-only).
 */
class RunProject extends Command
{
    use ResolvesProject;

    protected $signature = 'project:run
        {project : The project id}
        {--turns=1 : How many turns to run}
        {--stop-on-failure : Stop at the first turn that fails instead of carrying on}';

    protected $description = 'Run a discussion headlessly for a number of turns.';

    public function handle(TurnRunner $runner, SpokenTurns $spokenTurns): int
    {
        $project = $this->project();

        if ($project === null) {
            return self::FAILURE;
        }

        $turns = (int) $this->option('turns');

        if ($turns < 1) {
            $this->error('--turns must be at least 1.');

            return self::FAILURE;
        }

        $this->line("<info>{$project->title}</info> · {$project->pipeline} · {$project->model} · seed {$project->seed}");

        $spokenBefore = $spokenTurns->of($project)->count();
        $bar = $this->output->createProgressBar($turns);
        $bar->start();

        $ran = 0;
        $failed = 0;
        $stoppedBecause = null;

        for ($i = 0; $i < $turns; $i++) {
            try {
                $result = $runner->run($project->fresh());
            } catch (Throwable $e) {
                // TurnRunner handles stage failures itself, so an exception here is fatal for every further turn.
                $bar->finish();
                $this->newLine(2);
                $this->error('Aborted: '.class_basename($e).': '.$e->getMessage());

                return self::FAILURE;
            }

            $ran++;
            $bar->advance();

            if ($result->stop) {
                $stoppedBecause = $result->reason;

                if ($result->reason !== 'failed') {
                    break;
                }

                $failed++;

                if ($this->option('stop-on-failure')) {
                    break;
                }
            }
        }

        $bar->finish();
        $this->newLine(2);

        $spokenAfter = $spokenTurns->of($project)->count();

        $this->table(['', ''], [
            ['Turns attempted', $ran],
            ['Turns that spoke', $spokenAfter - $spokenBefore],
            ['Turns that failed', $failed],
            ['Budget', $project->turn_budget === null ? 'unlimited' : $spokenAfter.' / '.$project->turn_budget],
            ['Stopped because', $stoppedBecause ?? 'the requested turns were done'],
        ]);

        // A run that stops for a reason other than a failure did what it was asked
        // to; only a failure or an infrastructure error is worth a non-zero exit code.
        return ($failed > 0 && $this->option('stop-on-failure')) || $stoppedBecause === 'interrupted' ? self::FAILURE : self::SUCCESS;
    }
}

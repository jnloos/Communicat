<?php

namespace App\Console\Commands\Study;

use App\Console\Commands\Concerns\ResolvesActingUser;
use App\Services\Study\Planning\BatchSelection;
use App\Services\Study\Planning\PlanPreview;
use App\Services\Study\Planning\StudyPlanning;
use App\Services\Study\Studies\Studies;
use App\Services\Study\Studies\Study;
use Illuminate\Console\Command;
use InvalidArgumentException;

/**
 * Thesis study, see docs/study.md.
 *
 * Plans batches of a registered study: --dry-run shows what it would write, including
 * one real prompt per batch; --apply writes it, batch by batch, and can
 * be repeated after an abort. More batches later: append them to the study and plan them.
 */
class PlanStudy extends Command
{
    use ResolvesActingUser;

    protected $signature = 'study:plan
        {study : A registered study (config study.studies), e.g. main or mini}
        {--batches= : Batches to plan: all, a range S01-S03 or a list S01,S04}
        {--user= : Owner of the projects; default the first admin}
        {--dry-run : Show what would be written, write nothing}
        {--apply : Write the runs}';

    protected $description = 'Plan the runs of a registered study: preview them or write them.';

    public function handle(StudyPlanning $planning): int
    {
        if ($this->option('dry-run') === $this->option('apply')) {
            $this->error('Pass exactly one of --dry-run or --apply.');

            return self::FAILURE;
        }

        $request = $this->request();
        $owner = $request === null ? null : $this->actingUser();
        if ($owner === null) {
            return self::FAILURE;
        }

        $plan = $planning->prepare($request['study'], $request['batches']);
        $this->overview($planning->preview($plan, $owner, withPrompts: (bool) $this->option('dry-run')));

        if (! $plan->isAcceptable()) {
            return self::FAILURE;
        }

        if ($this->option('apply')) {
            $planning->apply($plan, $owner, fn (string $batch) => $this->line("Batch {$batch} written."));
            $this->info($this->summary($plan->batches));
        }

        return self::SUCCESS;
    }

    /** @return array{study: Study, batches: list<string>}|null */
    private function request(): ?array
    {
        $study = Studies::find($this->argument('study'));

        if ($study === null) {
            $this->error("No registered study is called {$this->argument('study')}; registered: ".implode(', ', Studies::names()).'.');

            return null;
        }

        try {
            $batches = BatchSelection::parse($study, (string) $this->option('batches'));
        } catch (InvalidArgumentException $e) {
            $this->error($e->getMessage().' Pass --batches=all, S01-S03 or S01,S04.');

            return null;
        }

        return ['study' => $study, 'batches' => $batches];
    }

    /** @param  list<string>  $batches */
    private function summary(array $batches): string
    {
        return match (true) {
            count($batches) === 1 => "Batch {$batches[0]} written.",
            default => 'Batches '.$batches[0].' to '.end($batches).' written ('.count($batches).' batches).',
        };
    }

    private function overview(array $preview): void
    {
        foreach ($preview['problems'] as $problem) {
            $this->error($problem);
        }

        foreach (PlanPreview::tables($preview) as $table) {
            $this->info($table['title']);
            $this->table($table['columns'], $table['rows']);
        }

        foreach ($preview['notes'] as $note) {
            $this->line($note);
        }

        foreach ($preview['prompts'] as $batch => $prompt) {
            $this->newLine();
            $this->info(__('study.plan.prompt', ['batch' => $batch]));
            $this->line($prompt);
        }
    }
}

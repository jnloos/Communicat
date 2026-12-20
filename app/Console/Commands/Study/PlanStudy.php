<?php

namespace App\Console\Commands\Study;

use App\Console\Commands\Concerns\ResolvesActingUser;
use App\Services\Study\Planning\PlanPreview;
use App\Services\Study\Planning\StudyPlanning;
use App\Services\Study\Studies\Studies;
use App\Services\Study\Studies\Study;
use Illuminate\Console\Command;

/**
 * Thesis study, see docs/study.md.
 *
 * Plans a scenario range of a registered study: --dry-run shows what it would write, including
 * one real prompt per scenario; --apply writes it, scenario by scenario, and can
 * be repeated after an abort. More scenarios later: append them to the study and plan their range.
 */
class PlanStudy extends Command
{
    use ResolvesActingUser;

    protected $signature = 'study:plan
        {study : A registered study (config study.studies), e.g. main or mini}
        {--scenarios= : Scenario range FROM-TO}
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

        $plan = $planning->prepare($request['study'], $request['from'], $request['to']);
        $this->overview($planning->preview($plan, $owner, withPrompts: (bool) $this->option('dry-run')));

        if (! $plan->isAcceptable()) {
            return self::FAILURE;
        }

        if ($this->option('apply')) {
            $planning->apply($plan, $owner, fn (int $scenario) => $this->line("Scenario {$scenario} written."));
            $this->info("Scenarios {$plan->from} to {$plan->to} written.");
        }

        return self::SUCCESS;
    }

    /** @return array{study: Study, from: int, to: int}|null */
    private function request(): ?array
    {
        $study = Studies::find($this->argument('study'));

        if ($study === null) {
            $this->error("No registered study is called {$this->argument('study')}; registered: ".implode(', ', Studies::names()).'.');

            return null;
        }

        if (preg_match('/^(\d+)-(\d+)$/', (string) $this->option('scenarios'), $range) !== 1) {
            $this->error('Pass --scenarios=FROM-TO.');

            return null;
        }

        return ['study' => $study, 'from' => (int) $range[1], 'to' => (int) $range[2]];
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

        if ($preview['runs']['total'] > 0) {
            $this->line(__('study.plan.duplicates', ['count' => $preview['duplicate_full_names']]));
        }

        foreach ($preview['prompts'] as $scenario => $prompt) {
            $this->newLine();
            $this->info(__('study.plan.prompt', ['scenario' => $scenario]));
            $this->line($prompt);
        }
    }
}

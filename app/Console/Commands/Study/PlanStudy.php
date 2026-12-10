<?php

namespace App\Console\Commands\Study;

use App\Console\Commands\Concerns\ResolvesActingUser;
use App\Services\Study\Planning\InvalidManifest;
use App\Services\Study\Planning\ManifestFolder;
use App\Services\Study\Planning\PlanPreview;
use App\Services\Study\Planning\StudyPlanning;
use Illuminate\Console\Command;

/**
 * Thesis study, see docs/study.md.
 *
 * Plans a scenario range of a manifest: --dry-run shows what it would write, including
 * one real prompt per scenario; --apply writes it, scenario by scenario, and can
 * be repeated after an abort. More scenarios later: append them to the manifest and plan their range.
 */
class PlanStudy extends Command
{
    use ResolvesActingUser;

    protected $signature = 'study:plan
        {manifest : A study folder (by name under resources/study/manifests, or a path) or a manifest JSON file}
        {--scenarios= : Scenario range FROM-TO}
        {--user= : Owner of the projects; default the first admin}
        {--dry-run : Show what would be written, write nothing}
        {--apply : Write the runs}';

    protected $description = 'Plan study runs from a manifest: preview them or write them.';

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

        $plan = $planning->prepare($request['json'], $request['from'], $request['to']);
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

    /** @return array{json: string, from: int, to: int}|null */
    private function request(): ?array
    {
        $path = $this->argument('manifest');
        $folder = is_dir($path) ? $path : (in_array($path, ManifestFolder::names(), true) ? ManifestFolder::path($path) : null);

        if ($folder === null && ! is_file($path)) {
            $this->error("No manifest or study folder at {$path}.");

            return null;
        }

        try {
            $json = $folder === null ? file_get_contents($path) : ManifestFolder::assemble($folder);
        } catch (InvalidManifest $exception) {
            $this->error(implode("\n", $exception->problems));

            return null;
        }

        if (preg_match('/^(\d+)-(\d+)$/', (string) $this->option('scenarios'), $range) !== 1) {
            $this->error('Pass --scenarios=FROM-TO.');

            return null;
        }

        return ['json' => $json, 'from' => (int) $range[1], 'to' => (int) $range[2]];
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

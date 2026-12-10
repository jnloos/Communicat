<?php

namespace App\Services\Study\Verify;

use App\Discussion\Metrics\SpokenTurns;
use App\Models\Expert;
use App\Models\Project;
use App\Models\TagValue;
use App\Services\Study\StudyRuns;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Thesis study, see docs/study.md.
 *
 * The rules of study:verify over the newest study's runs: one provenance per scenario (a later scenario may run
 * on newer code, one scenario may not), no run over its
 * turn budget, no speaker outside the run's cast. A duplicate turn index needs no rule: the unique index on
 * job_logs (project_id, turn_index) prevents it.
 *
 * A finding is `['rule' => key, 'message' => short English text, 'runs' => up to MAX_RUN_IDS project ids]`.
 */
final class IntegrityCheck
{
    private const CHUNK = 500;

    private const MAX_RUN_IDS = 20;

    /** @var array<int, true> project ids */
    private array $overrun = [];

    /** @var array<int, true> project ids */
    private array $strangers = [];

    /** @var list<array{rule: string, message: string, runs: list<int>}> */
    private array $violations = [];

    public function __construct(private readonly SpokenTurns $spokenTurns) {}

    /** @return list<array{rule: string, message: string, runs: list<int>}> the violations, empty when the study is clean */
    public function run(?string $study = null): array
    {
        $this->overrun = $this->strangers = $this->violations = [];
        $study ??= StudyRuns::newest();

        if ($study !== null) {
            $scenarios = TagValue::whereIn('tag_category_id', StudyRuns::categoryIds('scenario'))->pluck('name')->unique()->sort(SORT_NATURAL);

            foreach ($scenarios as $scenario) {
                $this->scanScenario($study, $scenario);
            }
        }

        return array_values(array_filter([
            ...$this->violations,
            $this->overrun === [] ? null : $this->finding('overrun', count($this->overrun).' run(s) have more spoken turns than their turn budget', array_keys($this->overrun)),
            $this->strangers === [] ? null : $this->finding('foreign_speaker', count($this->strangers).' run(s) have a spoken turn by someone who is not one of their personas', array_keys($this->strangers)),
        ]));
    }

    /** One finding as one line of text. */
    public static function line(array $finding): string
    {
        return "{$finding['rule']}: {$finding['message']}".($finding['runs'] === [] ? '' : ' (runs '.implode(', ', $finding['runs']).')');
    }

    /** One scenario: provenance and, per chunk of its runs, the turn rules. */
    private function scanScenario(string $study, string $scenario): void
    {
        $provenance = ['commit' => [], 'prompt hash' => [], 'model' => []];
        $dirty = [];

        StudyRuns::of($study, $scenario)->select('id', 'pipeline', 'turn_budget', 'run_config')->chunkById(self::CHUNK, function (Collection $runs) use (&$provenance, &$dirty) {
            foreach ($runs->whereNotNull('run_config') as $run) {
                $config = $run->run_config;
                $stamp = $config['provenance'] ?? [];

                $provenance['commit'][(string) ($stamp['commit'] ?? 'unknown')][] = $run->id;
                $provenance['prompt hash'][(string) ($stamp['prompt_views'] ?? 'unknown')][] = $run->id;
                $provenance['model'][($config['model']['key'] ?? '?').' / '.($config['model']['model'] ?? '?')][] = $run->id;

                if (($stamp['dirty'] ?? false) === true) {
                    $dirty[] = $run->id;
                }
            }

            $this->scanTurns($runs);
        }, 'id');

        foreach ($provenance as $what => $groups) {
            if (count($groups) > 1) {
                // The runs outside the most common value are the odd ones.
                $groups = collect($groups)->sortByDesc(fn (array $ids) => count($ids))->values();
                $this->violations[] = $this->finding('provenance', "Scenario {$scenario}: runs differ in {$what} ({$groups->count()} values)", $groups->slice(1)->flatten()->all());
            }
        }

        if ($dirty !== []) {
            $this->violations[] = $this->finding('provenance', "Scenario {$scenario}: ".count($dirty).' run(s) started on a dirty checkout', $dirty);
        }
    }

    /** @param  Collection<int, Project>  $runs */
    private function scanTurns(Collection $runs): void
    {
        $spoken = $this->spokenTurns->counts($runs);

        foreach ($runs as $run) {
            if ($run->turn_budget !== null && ($spoken[$run->id] ?? 0) > $run->turn_budget) {
                $this->overrun[$run->id] = true;
            }
        }

        // The cast recorded when the run started (TurnRunner), so a persona who spoke and left stays legitimate,
        // as in SpokenTurns. A run without a cast (not started, or written by hand) falls back to its seated experts.
        $cast = $runs->mapWithKeys(fn (Project $run) => [$run->id => collect($run->run_config['cast'] ?? [])->pluck('expert_id')->filter()->map(fn ($id) => (int) $id)->all()]);
        $bare = $cast->filter(fn (array $ids) => $ids === [])->keys()->all();
        $seated = $bare === [] ? collect() : DB::table('project_contributors')
            ->where('contributor_type', (new Expert)->getMorphClass())->whereIn('project_id', $bare)
            ->get(['project_id', 'contributor_id'])
            ->groupBy('project_id')
            ->map(fn (Collection $rows) => $rows->pluck('contributor_id')->map(fn ($id) => (int) $id)->all());

        foreach ($this->spokenTurns->speakers($runs) as $projectId => $experts) {
            if (array_diff($experts, $cast[$projectId] ?: ($seated[$projectId] ?? [])) !== []) {
                $this->strangers[$projectId] = true;
            }
        }
    }

    /**
     * @param  list<int>  $runs
     * @return array{rule: string, message: string, runs: list<int>}
     */
    private function finding(string $rule, string $message, array $runs): array
    {
        $runs = array_values(array_unique($runs));
        sort($runs);

        return ['rule' => $rule, 'message' => $message, 'runs' => array_slice($runs, 0, self::MAX_RUN_IDS)];
    }
}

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
 * study:verify rules over the newest study: no run over budget, no speaker outside the
 * seated experts. Duplicate turn indexes are already prevented by a unique index.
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
            $batches = TagValue::whereIn('tag_category_id', StudyRuns::categoryIds('batch'))->pluck('name')->unique()->sort(SORT_NATURAL);

            foreach ($batches as $batch) {
                $this->scanBatch($study, $batch);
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

    /** One batch: the turn rules, per chunk of its runs. */
    private function scanBatch(string $study, string $batch): void
    {
        StudyRuns::of($study, $batch)->select('id', 'pipeline', 'turn_budget')->chunkById(self::CHUNK, function (Collection $runs) {
            $this->scanTurns($runs);
        }, 'id');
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

        $seated = DB::table('project_contributors')
            ->where('contributor_type', (new Expert)->getMorphClass())->whereIn('project_id', $runs->modelKeys())
            ->get(['project_id', 'contributor_id'])
            ->groupBy('project_id')
            ->map(fn (Collection $rows) => $rows->pluck('contributor_id')->map(fn ($id) => (int) $id)->all());

        foreach ($this->spokenTurns->speakers($runs) as $projectId => $experts) {
            if (array_diff($experts, $seated[$projectId] ?? []) !== []) {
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

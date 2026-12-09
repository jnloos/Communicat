<?php

namespace App\Services\Study\Verify;

use App\Discussion\Metrics\SpokenTurns;
use App\Discussion\Values\JobStatus;
use App\Models\Expert;
use App\Models\JobLog;
use App\Models\Project;
use App\Models\StudyWave;
use App\Services\Study\Planning\PlanCheck;
use App\Services\Study\Planning\RunPlan;
use App\Services\Study\Progress\ErrorClass;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Thesis study, see docs/study.md.
 *
 * The integrity rules of study:verify over the newest study. Hard rules (a violation pauses the
 * study): plan conformance, one provenance per wave, complete turns, no duplicate turn index.
 * Warnings: odd message text, a selector that fails to parse. Blind like all monitoring: counts,
 * rule keys and run ids only, never a share of speaking, a profile or a pipeline's outcome.
 *
 * A finding is `['rule' => key, 'message' => short English text, 'runs' => up to max_run_ids project ids]`.
 */
final class IntegrityCheck
{
    public const PLAN_KEY = 'study.verify.plan';

    private const CHUNK = 500;

    /** The start of a message is enough to tell empty, short and refusing ones. */
    private const HEAD = 200;

    /** @var list<int> */
    private array $overrun = [];

    /** @var list<int> */
    private array $strangers = [];

    /** @var list<int> */
    private array $duplicates = [];

    /** @var array<int, int> project id => short or empty messages */
    private array $short = [];

    /** @var array<int, int> project id => refusing messages */
    private array $refusals = [];

    /** @var array<string, array{turns: int, parse: array<int, int>, fallback: array<int, int>}> */
    private array $selectors = [];

    /** @var list<array{rule: string, message: string, runs: list<int>}> */
    private array $violations = [];

    public function __construct(private readonly PlanCheck $plan, private readonly SpokenTurns $spokenTurns) {}

    /**
     * @param  bool  $fresh  plan the waves again now instead of reusing the last result
     * @return array{at: int, ok: bool, violations: list<array{rule: string, message: string, runs: list<int>}>, warnings: list<array{rule: string, message: string, runs: list<int>}>}
     */
    public function run(?string $study = null, bool $fresh = false): array
    {
        $this->reset();
        $study ??= StudyWave::latest('id')->value('study');

        if ($study !== null) {
            $this->planConformance($study, $fresh);

            foreach (StudyWave::where('study', $study)->orderBy('number')->get() as $wave) {
                $this->scanWave($wave);
            }
        }

        $violations = [...$this->violations, ...$this->completeness()];
        $warnings = [...$this->messageText(), ...$this->selectorHealth()];

        return ['at' => now()->timestamp, 'ok' => $violations === [], 'violations' => $violations, 'warnings' => $warnings];
    }

    private function reset(): void
    {
        $this->overrun = $this->strangers = $this->duplicates = $this->short = $this->refusals = $this->selectors = $this->violations = [];
    }

    /** Rule 1. PlanCheck replans every wave and loads every run with its relations: too heavy every 10 minutes, so hourly. */
    private function planConformance(string $study, bool $fresh): void
    {
        $last = Cache::get(self::PLAN_KEY);

        if ($fresh || $last === null || $last['study'] !== $study || now()->timestamp - $last['at'] >= config('study.verify.plan_every_minutes') * 60) {
            $last = ['study' => $study, 'at' => now()->timestamp, 'finding' => $this->planFinding($this->plan->run($study))];
            Cache::forever(self::PLAN_KEY, $last);
        }

        if ($last['finding'] !== null) {
            $this->violations[] = $last['finding'];
        }
    }

    /** @return array{rule: string, message: string, runs: list<int>}|null */
    private function planFinding(array $report): ?array
    {
        if ($report['deviations'] === []) {
            return null;
        }

        $deviations = collect($report['deviations']);
        $whats = $deviations->pluck(1)->unique()->take(3)->implode(', ');

        // "project 12" names a stray project, any other key a planned run, found again by its uuid.
        $keys = $deviations->pluck(0)->unique()->take(config('study.verify.max_run_ids'))->values();
        $strays = $keys->filter(fn (string $key) => preg_match('/^project \d+$/', $key))->map(fn (string $key) => (int) substr($key, 8));
        $planned = Project::whereIn('uuid', $keys->reject(fn (string $key) => str_starts_with($key, 'project '))->map(RunPlan::uuidOf(...))->all())->pluck('id');

        return $this->finding('plan', "{$deviations->count()} deviation(s) from the plan, e.g. {$whats}", $strays->merge($planned)->all());
    }

    /** One wave: provenance (rule 2) and, per chunk of its runs, the rules that read turns and messages. */
    private function scanWave(StudyWave $wave): void
    {
        $provenance = ['commit' => [], 'prompt hash' => [], 'model' => []];
        $dirty = [];

        $wave->runs()->select('id', 'pipeline', 'turn_budget', 'run_config')->chunkById(self::CHUNK, function (Collection $runs) use (&$provenance, &$dirty) {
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
            $this->scanMessages($runs->modelKeys());
            $this->scanSelectors($runs);
        }, 'id');

        foreach ($provenance as $what => $groups) {
            if (count($groups) > 1) {
                // The runs outside the most common value are the odd ones.
                $groups = collect($groups)->sortByDesc(fn (array $ids) => count($ids))->values();
                $this->violations[] = $this->finding('provenance', "Wave {$wave->number}: runs differ in {$what} ({$groups->count()} values)", $groups->slice(1)->flatten()->all());
            }
        }

        if ($dirty !== []) {
            $this->violations[] = $this->finding('provenance', 'Wave '.$wave->number.': '.count($dirty).' run(s) started on a dirty checkout', $dirty);
        }
    }

    /** @param  Collection<int, Project>  $runs */
    private function scanTurns(Collection $runs): void
    {
        $spoken = $this->spokenTurns->counts($runs);

        foreach ($runs as $run) {
            if ($run->turn_budget !== null && ($spoken[$run->id] ?? 0) > $run->turn_budget) {
                $this->overrun[] = $run->id;
            }
        }

        $seated = DB::table('project_contributors')
            ->where('contributor_type', (new Expert)->getMorphClass())->whereIn('project_id', $runs->modelKeys())
            ->get(['project_id', 'contributor_id'])
            ->groupBy('project_id')
            ->map(fn (Collection $rows) => $rows->pluck('contributor_id')->map(fn ($id) => (int) $id)->all());

        foreach ($this->spokenTurns->speakers($runs) as $projectId => $experts) {
            if (array_diff($experts, $seated[$projectId] ?? []) !== []) {
                $this->strangers[] = $projectId;
            }
        }

        array_push($this->duplicates, ...DB::table('job_logs')
            ->whereIn('project_id', $runs->modelKeys())->whereNotNull('turn_index')
            ->groupBy('project_id', 'turn_index')->havingRaw('count(*) > 1')
            ->pluck('project_id')->map(fn ($id) => (int) $id)->all());
    }

    /** @param  list<int>  $ids */
    private function scanMessages(array $ids): void
    {
        $min = config('study.verify.min_message_chars');
        $patterns = config('study.verify.refusal_patterns');

        DB::table('messages')->whereIn('project_id', $ids)->whereNotNull('expert_id')
            ->selectRaw('id, project_id, substr(content, 1, '.self::HEAD.') as head')
            ->chunkById(2000, function (Collection $messages) use ($min, $patterns) {
                foreach ($messages as $message) {
                    $head = trim((string) $message->head);

                    if (mb_strlen($head) < $min) {
                        $this->short[$message->project_id] = ($this->short[$message->project_id] ?? 0) + 1;
                    }

                    if (collect($patterns)->contains(fn (string $pattern) => preg_match($pattern, $head) === 1)) {
                        $this->refusals[$message->project_id] = ($this->refusals[$message->project_id] ?? 0) + 1;
                    }
                }
            });
    }

    /** Rule 7's data: finished turns of the last hour of the pipelines that select a speaker. */
    private function scanSelectors(Collection $runs): void
    {
        $byPipeline = $runs->whereIn('pipeline', config('study.verify.selector_pipelines'))->groupBy('pipeline');

        foreach ($byPipeline as $pipeline => $selecting) {
            $this->selectors[$pipeline] ??= ['turns' => 0, 'parse' => [], 'fallback' => []];

            JobLog::whereIn('project_id', $selecting->modelKeys())
                ->whereIn('status', [JobStatus::Failed, JobStatus::Success])
                ->where('finished_at', '>=', now()->subHour())
                ->get(['project_id', 'status', 'error', 'selection'])
                ->each(function (JobLog $log) use ($pipeline) {
                    $signals = $log->selection['signals'] ?? [];
                    $this->selectors[$pipeline]['turns']++;

                    if ($log->status === JobStatus::Failed && ErrorClass::of($log->error) === 'ParseFailure') {
                        $this->selectors[$pipeline]['parse'][$log->project_id] = ($this->selectors[$pipeline]['parse'][$log->project_id] ?? 0) + 1;
                    }

                    // The selectors record a fallback as signals.fallback (pick) or a non-empty signals.fallbacks (bids).
                    if (($signals['fallback'] ?? false) === true || ! empty($signals['fallbacks'])) {
                        $this->selectors[$pipeline]['fallback'][$log->project_id] = ($this->selectors[$pipeline]['fallback'][$log->project_id] ?? 0) + 1;
                    }
                });
        }
    }

    /** Rule 3. A run is done at its budget, so "done runs have exactly the budget" is "no run has more". */
    private function completeness(): array
    {
        return array_values(array_filter([
            $this->overrun === [] ? null : $this->finding('overrun', count($this->overrun).' run(s) have more spoken turns than their turn budget', $this->overrun),
            $this->strangers === [] ? null : $this->finding('foreign_speaker', count($this->strangers).' run(s) have a spoken turn by someone who is not one of their personas', $this->strangers),
            $this->duplicates === [] ? null : $this->finding('duplicate_turn', count($this->duplicates).' duplicate (project, turn index) pair(s) in job_logs', $this->duplicates),
        ]));
    }

    /** Rule 6. */
    private function messageText(): array
    {
        return array_values(array_filter([
            $this->short === [] ? null : $this->finding('message_short', array_sum($this->short).' spoken message(s) empty or under '.config('study.verify.min_message_chars').' characters', array_keys($this->short)),
            $this->refusals === [] ? null : $this->finding('message_refusal', array_sum($this->refusals).' spoken message(s) look like a refusal', array_keys($this->refusals)),
        ]));
    }

    /** Rule 7. Technical errors of the speaker selection only; no outcome is compared between pipelines. */
    private function selectorHealth(): array
    {
        $rate = config('study.verify.selector_failure_rate');
        $warnings = [];

        foreach ($this->selectors as $pipeline => $seen) {
            $parse = array_sum($seen['parse']);
            $fallback = array_sum($seen['fallback']);

            if ($seen['turns'] >= config('study.verify.selector_min_turns') && ($parse / $seen['turns'] > $rate || $fallback / $seen['turns'] > $rate)) {
                $warnings[] = $this->finding('selector_failures', "{$pipeline}: of {$seen['turns']} turns in the last hour, {$parse} failed on a ParseFailure and {$fallback} used a fallback selection",
                    [...array_keys($seen['parse']), ...array_keys($seen['fallback'])]);
            }
        }

        return $warnings;
    }

    /**
     * @param  list<int>  $runs
     * @return array{rule: string, message: string, runs: list<int>}
     */
    private function finding(string $rule, string $message, array $runs): array
    {
        $runs = array_values(array_unique($runs));
        sort($runs);

        return ['rule' => $rule, 'message' => $message, 'runs' => array_slice($runs, 0, config('study.verify.max_run_ids'))];
    }
}

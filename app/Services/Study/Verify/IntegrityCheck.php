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
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Thesis study, see docs/study.md.
 *
 * The integrity rules of study:verify over the newest study. Hard rules (a violation alerts; a
 * new duplicate_turn or overrun also pauses the study, see study.verify.pause_rules): plan conformance, one provenance per wave, complete turns, no duplicate turn index.
 * Warnings: odd message text, a selector that fails to parse. Blind like all monitoring: counts,
 * rule keys and run ids only, never a share of speaking, a profile or a pipeline's outcome.
 *
 * A finding is `['rule' => key, 'message' => short English text, 'runs' => up to max_run_ids project ids]`.
 *
 * Only waves with applied_at are judged: WavePlanning::apply writes the wave row first and its runs after.
 *
 * Cost, so it can run every 10 minutes. The scan is incremental unless `$fresh` or without a stored state
 * (cache SCAN_KEY:study). The state holds a cursor (the newest messages id, the time of the last scan)
 * and what the scans found so far: the run ids of overrun, foreign_speaker and duplicate_turn, and the
 * short and refusing message counts per run.
 * - messages: only ids above the cursor are read; their counts are added to the stored ones.
 * - turn rules (budget, speaker, duplicate index): only runs with a job_logs row updated since the last scan
 *   are judged again (a row is created at the start of a turn and updated when it ends, so the id alone would
 *   miss the end). Such a run is dropped from the stored sets first, so a fixed run clears.
 * - a run no scan touches keeps its stored findings; they vanish only in a `--fresh` run, which recomputes all.
 * - provenance reads run_config of every run each time, and the selector rule reads the finished turns of the
 *   last hour each time: a one-hour window cannot be cut by a cursor. Both are bounded, neither scans messages.
 * Plan conformance is cached hourly (planConformance).
 *
 * evidence() hands VerifyStudy the full, uncapped ids and values behind each hard finding, by key; VerifyStudy
 * uses them to tell a new violation from a known one.
 */
final class IntegrityCheck
{
    public const PLAN_KEY = 'study.verify.plan';

    public const SCAN_KEY = 'study.verify.scan';

    private const CHUNK = 500;

    /** The start of a message is enough to tell empty, short and refusing ones. */
    private const HEAD = 200;

    /** @var array<int, true> project ids */
    private array $overrun = [];

    /** @var array<int, true> project ids */
    private array $strangers = [];

    /** @var array<int, true> project ids */
    private array $duplicates = [];

    /** @var array<int, true>|null runs whose turn rules are judged again; null = all */
    private ?array $touched = null;

    private ?string $study = null;

    private int $messagesFrom = 0;

    private int $messagesTo = 0;

    /** @var array<string, list<int|string>> hard finding key => every run id or value behind it */
    private array $evidence = [];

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
        $this->study = $study;

        if ($study !== null) {
            $startedAt = now()->timestamp;
            $this->beginScan($study, $fresh ? null : Cache::get(self::SCAN_KEY.':'.$study));
            $this->planConformance($study, $fresh);

            foreach ($this->appliedWaves($study)->get() as $wave) {
                $this->scanWave($wave);
            }

            Cache::forever(self::SCAN_KEY.':'.$study, [
                'study' => $study, 'at' => $startedAt, 'messages' => $this->messagesTo,
                'overrun' => array_keys($this->overrun), 'strangers' => array_keys($this->strangers), 'duplicates' => array_keys($this->duplicates),
                'short' => $this->short, 'refusals' => $this->refusals,
            ]);
        }

        $violations = [...$this->violations, ...$this->completeness()];
        $warnings = [...$this->messageText(), ...$this->selectorHealth()];

        return ['at' => now()->timestamp, 'ok' => $violations === [], 'violations' => $violations, 'warnings' => $warnings];
    }

    /** @return array<string, list<int|string>> hard finding key => every run id (or provenance value) behind the last run()'s violations, uncapped */
    public function evidence(): array
    {
        return $this->evidence;
    }

    /** The study the last run() judged (null: no wave yet); VerifyStudy keeps its known findings per study. */
    public function study(): ?string
    {
        return $this->study;
    }

    private function reset(): void
    {
        $this->overrun = $this->strangers = $this->duplicates = $this->short = $this->refusals = $this->selectors = $this->violations = $this->evidence = [];
        $this->touched = $this->study = null;
        $this->messagesFrom = $this->messagesTo = 0;
    }

    /** @return Builder<StudyWave> */
    private function appliedWaves(string $study)
    {
        return StudyWave::where('study', $study)->whereNotNull('applied_at')->orderBy('number');
    }

    /** Loads what earlier scans found and the cursor, or starts a full scan (null state or another study). */
    private function beginScan(string $study, ?array $state): void
    {
        $this->messagesTo = (int) DB::table('messages')->max('id');

        if (($state['study'] ?? null) !== $study) {
            return;
        }

        $this->messagesFrom = $state['messages'];
        $this->overrun = array_fill_keys($state['overrun'], true);
        $this->strangers = array_fill_keys($state['strangers'], true);
        $this->duplicates = array_fill_keys($state['duplicates'], true);
        $this->short = $state['short'];
        $this->refusals = $state['refusals'];
        $this->touched = array_fill_keys(JobLog::where('updated_at', '>=', now()->setTimestamp($state['at']))->distinct()->pluck('project_id')->all(), true);
    }

    /** Rule 1. PlanCheck replans every wave and loads every run with its relations: too heavy every 10 minutes, so hourly. */
    private function planConformance(string $study, bool $fresh): void
    {
        $last = Cache::get(self::PLAN_KEY);
        // A wave applied (or removed) since the last plan check changes what is planned: do not reuse the result.
        $waves = $this->appliedWaves($study)->pluck('id')->map(fn ($id) => (int) $id)->all();

        if ($fresh || $last === null || $last['study'] !== $study || ! isset($last['evidence']) || ($last['waves'] ?? null) !== $waves || now()->timestamp - $last['at'] >= config('study.verify.plan_every_minutes') * 60) {
            [$finding, $evidence] = $this->planFinding($this->plan->run($study, appliedOnly: true));
            $last = ['study' => $study, 'at' => now()->timestamp, 'waves' => $waves, 'finding' => $finding, 'evidence' => $evidence];
            Cache::forever(self::PLAN_KEY, $last);
        }

        if ($last['finding'] !== null) {
            $this->violations[] = $last['finding'];
            $this->evidence['plan'] = $last['evidence'];
        }
    }

    /**
     * The evidence is the deviation keys (a planned run's key, "project N" for a stray), not project ids: a planned
     * run that is missing resolves to no project, and would never be new. Internal only, a key encodes the profile.
     *
     * @return array{0: array{rule: string, message: string, runs: list<int>}|null, 1: list<string>} the finding and every deviation key behind it
     */
    private function planFinding(array $report): array
    {
        if ($report['deviations'] === []) {
            return [null, []];
        }

        $deviations = collect($report['deviations']);
        $whats = $deviations->pluck(1)->unique()->take(3)->implode(', ');

        // "project 12" names a stray project, any other key a planned run, found again by its uuid.
        $keys = $deviations->pluck(0)->unique()->values();
        $strays = $keys->filter(fn (string $key) => preg_match('/^project \d+$/', $key))->map(fn (string $key) => (int) substr($key, 8));
        $planned = $keys->reject(fn (string $key) => str_starts_with($key, 'project '))->map(RunPlan::uuidOf(...))->chunk(self::CHUNK)
            ->flatMap(fn (Collection $uuids) => Project::whereIn('uuid', $uuids->all())->pluck('id'));
        $ids = $strays->merge($planned)->map(fn ($id) => (int) $id)->unique()->sort()->values()->all();

        return [$this->finding('plan', "{$deviations->count()} deviation(s) from the plan, e.g. {$whats}", $ids), $keys->sort()->values()->all()];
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
                // Newness is judged by the values present (all of them), not by the odd runs: a majority that flips is no news.
                $values = array_map('strval', array_keys($groups));
                $groups = collect($groups)->sortByDesc(fn (array $ids) => count($ids))->values();
                $this->violations[] = $this->finding('provenance', "Wave {$wave->number}: runs differ in {$what} ({$groups->count()} values)", $groups->slice(1)->flatten()->all(), "provenance:{$wave->number}:{$what}", $values);
            }
        }

        if ($dirty !== []) {
            $this->violations[] = $this->finding('provenance', 'Wave '.$wave->number.': '.count($dirty).' run(s) started on a dirty checkout', $dirty, "provenance:{$wave->number}:dirty", ['dirty']);
        }
    }

    /** @param  Collection<int, Project>  $runs */
    private function scanTurns(Collection $runs): void
    {
        if ($this->touched !== null) {
            $runs = $runs->filter(fn (Project $run) => isset($this->touched[$run->id]))->values();
        }

        if ($runs->isEmpty()) {
            return;
        }

        foreach ($runs as $run) {
            unset($this->overrun[$run->id], $this->strangers[$run->id], $this->duplicates[$run->id]);
        }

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

        foreach (DB::table('job_logs')
            ->whereIn('project_id', $runs->modelKeys())->whereNotNull('turn_index')
            ->groupBy('project_id', 'turn_index')->havingRaw('count(*) > 1')
            ->pluck('project_id') as $projectId) {
            $this->duplicates[(int) $projectId] = true;
        }
    }

    /** @param  list<int>  $ids */
    private function scanMessages(array $ids): void
    {
        $min = config('study.verify.min_message_chars');
        $patterns = config('study.verify.refusal_patterns');

        DB::table('messages')->whereIn('project_id', $ids)->whereNotNull('expert_id')
            ->where('id', '>', $this->messagesFrom)->where('id', '<=', $this->messagesTo)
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
            $this->overrun === [] ? null : $this->finding('overrun', count($this->overrun).' run(s) have more spoken turns than their turn budget', array_keys($this->overrun), 'overrun'),
            $this->strangers === [] ? null : $this->finding('foreign_speaker', count($this->strangers).' run(s) have a spoken turn by someone who is not one of their personas', array_keys($this->strangers), 'foreign_speaker'),
            $this->duplicates === [] ? null : $this->finding('duplicate_turn', count($this->duplicates).' run(s) have a duplicate turn index in job_logs', array_keys($this->duplicates), 'duplicate_turn'),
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
     * @param  string|null  $key  set for a hard finding: its evidence (the full run ids, or $items) is kept for evidence()
     * @param  list<int|string>|null  $items
     * @return array{rule: string, message: string, runs: list<int>}
     */
    private function finding(string $rule, string $message, array $runs, ?string $key = null, ?array $items = null): array
    {
        $runs = array_values(array_unique($runs));
        sort($runs);

        if ($key !== null) {
            $this->evidence[$key] = $items ?? $runs;
        }

        return ['rule' => $rule, 'message' => $message, 'runs' => array_slice($runs, 0, config('study.verify.max_run_ids'))];
    }
}

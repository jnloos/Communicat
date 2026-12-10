<?php

namespace App\Discussion;

use App\Discussion\Metrics\SpokenTurns;
use App\Discussion\Pipelines\DeclaresDecisionModel;
use App\Discussion\Pipelines\PipelineRegistry;
use App\Discussion\Pipelines\TurnPipeline;
use App\Discussion\Support\CodeProvenance;
use App\Discussion\Support\PersonaLines;
use App\Discussion\Support\PromptRenderer;
use App\Discussion\Support\TextLength;
use App\Discussion\Values\JobStatus;
use App\Discussion\Values\ModelConfig;
use App\Discussion\Values\TurnResult;
use App\Events\JobLogged;
use App\Models\Expert;
use App\Models\JobLog;
use App\Models\Project;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Pipeline\Pipeline;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Runs exactly one turn of whatever pipeline the project names, and measures
 * it. Measuring lives here, not in a stage, so no pipeline can leave it out and
 * failed turns are counted too. Knows nothing about queues, viewers or the UI.
 */
class TurnRunner
{
    /** Stop reason: another job of the same run took this turn index first (job_logs is unique per project and index). */
    public const TURN_TAKEN = 'turn_taken';

    /** Stop reason: the run has spoken all its turns. */
    public const TURN_BUDGET = 'turn_budget';

    public function __construct(
        private readonly PipelineRegistry $pipelines,
        private readonly PromptRenderer $prompts,
        private readonly SpokenTurns $spokenTurns,
        private readonly CodeProvenance $provenance,
    ) {}

    public function run(Project $project): TurnResult
    {
        if ($project->contributingExperts()->isEmpty()) {
            return TurnResult::stop('no_candidates');
        }

        if ($this->budgetIsSpent($project)) {
            return TurnResult::stop(self::TURN_BUDGET);
        }

        // A configuration error, not a model answer: no turn would ever succeed,
        // so it fails loudly instead of logging the same failed turn each time.
        if (! $project->hasTopic()) {
            throw MissingTopic::in($project);
        }

        $pipeline = $this->pipelines->resolve($project->pipeline);

        // A fixed decision maker that cannot be reached (no key) fails here, before a job log
        // exists and before the team model is paid for a turn that could never be decided:
        // it is a configuration error, not a failed turn, and it stays out of the failure rate.
        if ($pipeline instanceof DeclaresDecisionModel) {
            $pipeline->assertDecisionModelReady();
        }

        $this->snapshotRunConfig($project, $pipeline);

        // The unique (project_id, turn_index) index is the guard: a job that lost the race for the
        // index runs no turn and calls no model, the winner owns the run.
        try {
            $log = JobLog::create([
                'job_class' => static::class,
                'project_id' => $project->id,
                'status' => JobStatus::Running,
                'started_at' => now(),
                'turn_index' => (int) JobLog::where('project_id', $project->id)->max('turn_index') + 1,
            ]);
        } catch (UniqueConstraintViolationException) {
            return TurnResult::stop(self::TURN_TAKEN);
        }

        JobLogged::dispatch($log);

        $payload = new TurnPayload($project, $log->turn_index, $log->id);

        try {
            app(Pipeline::class)->send($payload)->through($pipeline->stages())->thenReturn();
        } catch (Throwable $e) {
            Log::error(sprintf('Turn %d of project %d failed: %s', $log->turn_index, $project->id, $e->getMessage()), ['exception' => $e]);

            $status = TransientFailure::is($e) ? JobStatus::Interrupted : JobStatus::Failed;
            $this->finish($log, $payload, $status, class_basename($e).': '.ErrorText::of($e));

            // The turn is on record; an error no later turn can get past ends the run instead.
            if ($e instanceof AbortsRun) {
                throw $e;
            }

            return TurnResult::stop($status->value);
        }

        $this->finish($log, $payload, JobStatus::Success, null);

        return $payload->stop ? TurnResult::stop((string) $payload->reason) : TurnResult::proceed();
    }

    private function budgetIsSpent(Project $project): bool
    {
        if ($project->turn_budget === null) {
            return false;
        }

        // Spoken turns, not turns that finished cleanly: a turn can speak and then
        // fail in Summarize, and it still consumed budget. SpokenTurns owns that rule.
        $done = $this->spokenTurns->of($project)->count();

        return $done >= $project->turn_budget;
    }

    /** Freeze what this run means, once, so it stays reproducible after the code moves on. */
    private function snapshotRunConfig(Project $project, TurnPipeline $pipeline): void
    {
        if ($project->run_config !== null) {
            return;
        }

        $model = ModelConfig::fromConfig($project->model);

        $project->run_config = [
            'pipeline' => $project->pipeline,
            'stages' => $pipeline->stages(),
            'model' => $model->toArray(),
            // Which code and prompt texts this run started with. Older runs lack the key.
            'provenance' => $this->provenance->toArray($model),
            // A fixed decision maker that is not the team's model (the Jev pipelines): which one,
            // what it decides, and the settings that shape what it answers. Every later request
            // reads this and not the live config. Absent for every other pipeline.
            ...($pipeline instanceof DeclaresDecisionModel ? ['decision_model' => $pipeline->decisionModel()->toArray()] : []),
            'summarize_threshold' => $project->summarizeThreshold(),
            'summarize_oldest' => $project->summarizeOldest(),
            'system_prompt' => $this->prompts->system(),
            'attribute_visibility' => array_map(fn ($level) => $level->value, PersonaLines::liveVisibilitiesOf($project)),
            // The prompts read topic and descriptions live; this is the record, and the
            // locks on a started run (EditProject, Expert::isLocked()) keep the two equal.
            'topic' => $project->description,

            // Who sat where, with which attributes. The role is one of them and the
            // study's manipulation -- a run where one seat reads "Teacher" among
            // "Student" is the status condition, one where all four read
            // "Student" is its control. Recording it here rather than
            // reconstructing it later from the personas matters because a
            // persona can be renamed or re-described after the run; this cannot.
            'cast' => $project->contributingExperts()
                ->map(fn (Expert $expert) => [
                    'seat' => $expert->pivot?->seat,
                    'expert_id' => $expert->id,
                    'name' => $expert->name,
                    'description' => $expert->description,
                    // The rendered attribute lines, whatever the visibility, so
                    // PersonaLines reads these and never a template edited later.
                    'attributes' => PersonaLines::snapshotFor($expert),
                ])
                ->sortBy('seat')
                ->values()
                ->all(),
        ];
        $project->save();
    }

    private function finish(JobLog $log, TurnPayload $payload, JobStatus $status, ?string $error): void
    {
        $log->update(['status' => $status, 'finished_at' => now(), 'error' => $error] + $this->measure($payload));

        JobLogged::dispatch($log->fresh());
    }

    /** Only the public contribution counts towards words and chars; thoughts are measured apart. */
    private function measure(TurnPayload $payload): array
    {
        $measured = [];

        if ($payload->hasSelection()) {
            $speaker = $payload->selection()->speaker;
            $thought = $payload->thoughtOf($speaker);

            $measured += [
                'expert_id' => $speaker->id,
                'seat' => $speaker->pivot?->seat,
                'selection' => $payload->selection()->toArray($payload->project->promptIds()),
                'thought_words' => $thought === null ? null : TextLength::words($thought->text),
                'thought_chars' => $thought === null ? null : TextLength::chars($thought->text),
            ];
        }

        if ($payload->hasContribution()) {
            $contribution = $payload->contribution();

            $measured += [
                'words' => TextLength::words($contribution->text),
                'chars' => TextLength::chars($contribution->text),
                'reasoning_tokens' => $contribution->completion->reasoningTokens,
            ];
        }

        return $measured;
    }
}

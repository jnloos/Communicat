<?php

namespace App\Discussion\Selectors;

use App\Discussion\Agents\SelectorAgent;
use App\Discussion\Memory\Memory;
use App\Discussion\Schemas\SpeakerChoiceSchema;
use App\Discussion\Support\PromptRenderer;
use App\Discussion\Support\TieBreaker;
use App\Discussion\TurnPayload;
use App\Discussion\Values\ModelConfig;
use App\Discussion\Values\Selection;
use App\Discussion\Values\SelectionRecord;
use App\Models\Expert;
use App\Models\Project;

/**
 * One model call picks the next speaker from History and Long-Term, never from private thoughts
 * (cf. AutoGen GroupChatManager). It only picks, because an instruction would steer the word
 * count.
 */
class OrchestratorSelector implements SpeakerSelector
{
    public function __construct(
        private readonly PromptRenderer $prompts,
        private readonly Memory $memory,
        private readonly TieBreaker $tieBreaker,
    ) {}

    public function select(TurnPayload $payload): Selection
    {
        $project = $payload->project;

        // The schema is handed the tokens of everyone at the table, so the model
        // can only answer with one of them instead of being asked politely to.
        $tokens = array_keys($project->promptIds());

        $completion = (new SelectorAgent(
            ModelConfig::fromConfig($project->model),
            $payload->jobLogId,
            schema: SpeakerChoiceSchema::class,
            schemaArgs: [$tokens],
        ))->ask($this->prompts->render('prompts.select.orchestrator', [
            'project' => $project,
            'memory' => $this->memory->viewFor($project),
        ] + $this->prompts->participants($project)));

        $reasoning = $completion->field('reasoning');
        $token = $completion->field('speaker');
        $speaker = $this->resolve($project, $token);

        if ($speaker !== null) {
            return new Selection(
                speaker: $speaker,
                selector: class_basename(static::class),
                signals: SelectionRecord::pickSignals($token, fallback: false),
                reasoning: $reasoning,
            );
        }

        return new Selection(
            speaker: $this->tieBreaker->pick($project->contributingExperts()->values()->all(), $project, $payload->turnIndex),
            selector: class_basename(static::class),
            signals: SelectionRecord::pickSignals($token, fallback: true),
            reasoning: $reasoning,
            tieBroken: true,
        );
    }

    /** Only a contributing expert may speak; a user token or an unknown seat falls back. */
    private function resolve(Project $project, string $token): ?Expert
    {
        $contributor = $project->contributorByPromptId($token);

        return $contributor instanceof Expert ? $contributor : null;
    }
}

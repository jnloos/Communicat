<?php

namespace App\Discussion\Selectors;

use App\Discussion\Schemas\ThoughtWithPrioritySchema;
use App\Discussion\Support\TieBreaker;
use App\Discussion\TurnPayload;
use App\Discussion\Values\Selection;
use App\Discussion\Values\SelectionRecord;
use App\Models\Expert;

/**
 * The floor goes to the highest bid the agents made in ThinkAndPrioritize. No
 * model call of its own: the bids are already in the payload, so the selector is
 * pure evaluation.
 *
 * A missing or unreadable bid counts as the lowest and is listed under
 * signals.fallbacks — never as a reason to end the run, and never as a reason to
 * exclude that agent, which would let a single bad answer silence them for good.
 */
class HighestBidSelector implements SpeakerSelector
{
    public function __construct(private readonly TieBreaker $tieBreaker) {}

    public function select(TurnPayload $payload): Selection
    {
        $experts = $payload->project->contributingExperts();

        $bids = [];
        $fallbacks = [];

        foreach ($experts as $expert) {
            $priority = $payload->thoughtOf($expert)?->priority;

            if ($priority === null) {
                $fallbacks[] = $payload->project->promptIdOf($expert);
                $priority = ThoughtWithPrioritySchema::LOWEST;
            }

            $bids[$payload->project->promptIdOf($expert)] = $priority;
        }

        $top = max($bids);
        $leaders = $experts->filter(fn (Expert $expert) => $bids[$payload->project->promptIdOf($expert)] === $top)->values()->all();
        $tie = count($leaders) > 1;

        return new Selection(
            speaker: $tie ? $this->tieBreaker->pick($leaders, $payload->project, $payload->turnIndex) : $leaders[0],
            selector: class_basename(static::class),
            signals: SelectionRecord::bidSignals($bids, $fallbacks),
            tieBroken: $tie,
        );
    }
}

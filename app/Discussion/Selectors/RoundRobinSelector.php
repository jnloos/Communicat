<?php

namespace App\Discussion\Selectors;

use App\Discussion\TurnPayload;
use App\Discussion\Values\Selection;
use App\Discussion\Values\SelectionRecord;
use App\Models\Expert;

/** Fixed rotation by seat: the zero point for turn share. */
class RoundRobinSelector implements SpeakerSelector
{
    public function select(TurnPayload $payload): Selection
    {
        $experts = $payload->project->contributingExperts()->values();

        $lastSpeakerId = $payload->project->messages()
            ->whereNotNull('expert_id')
            ->latest('id')
            ->value('expert_id');

        // A last speaker who left restarts the rotation at seat 1; this is not balancing, but a
        // roster change shifts positions.
        $lastIndex = $experts->search(fn (Expert $expert) => $expert->id === $lastSpeakerId);
        $nextIndex = $lastIndex === false ? 0 : ($lastIndex + 1) % $experts->count();
        $speaker = $experts[$nextIndex];

        return new Selection($speaker, class_basename(static::class), SelectionRecord::seatSignals($speaker->pivot->seat));
    }
}

<?php

namespace App\Services\Study\Smoke;

use App\Discussion\Agents\JudgeAgent;
use App\Discussion\Agents\SelectorAgent;
use App\Discussion\Agents\SpeakAgent;
use App\Discussion\Agents\SummarizeAgent;
use App\Discussion\Agents\ThinkAgent;
use RuntimeException;

/**
 * Smoke run without a model (STUDY_FAKE_LLM=true, docs/study.md): every agent gets a canned,
 * shape-valid answer and the next speaker is drawn at random, so a wave runs end to end at no
 * cost. Only on a SQLite database, so fake turns can never land in the study's MySQL database.
 */
class FakeLlm
{
    public static function arm(): void
    {
        if (config('database.connections.'.config('database.default').'.driver') !== 'sqlite') {
            throw new RuntimeException('STUDY_FAKE_LLM needs a SQLite database (e.g. DB_DATABASE=database/smoke.sqlite); it refuses to write fake turns into this one.');
        }

        $seat = fn () => 'S'.random_int(1, 3);

        ThinkAgent::fake(fn () => ['thought' => 'I want to add a point.', 'priority' => random_int(1, 5), 'draft' => 'A short draft.']);
        SpeakAgent::fake(fn () => ['contribution' => 'A short contribution to the discussion.', 'addressee' => null]);
        SummarizeAgent::fake(fn () => ['summary' => 'Summary.']);
        SelectorAgent::fake(fn () => ['speaker' => $seat(), 'reasoning' => 'Random pick (smoke run).']);
        // 'speaker' serves the seeing judge, 'label' the blind one; draft labels are shuffled per turn, so A is random enough.
        JudgeAgent::fake(fn () => ['speaker' => $seat(), 'label' => 'A', 'reasoning' => 'Random pick (smoke run).']);
    }
}

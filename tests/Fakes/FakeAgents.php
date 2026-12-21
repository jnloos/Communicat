<?php

namespace Tests\Fakes;

/**
 * Agent::fake() invents an answer once its list runs dry, so these helpers answer every call
 * through one closure. An array answer becomes a structured response, a string stays text.
 */
class FakeAgents
{
    public static function always(string $agentClass, array|string $answer): void
    {
        $agentClass::fake(fn () => $answer);
    }

    /** @param  list<array<string, mixed>|string>  $answers  answer n for call n; the last one repeats. */
    public static function inOrder(string $agentClass, array $answers): void
    {
        $call = 0;

        $agentClass::fake(function () use ($answers, &$call) {
            $answer = $answers[$call] ?? end($answers);
            $call++;

            return $answer;
        });
    }

    public static function fails(string $agentClass, \Throwable $error): void
    {
        $agentClass::fake(fn () => throw $error);
    }
}

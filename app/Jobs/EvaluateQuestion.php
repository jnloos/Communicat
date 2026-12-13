<?php

namespace App\Jobs;

use App\Discussion\Metrics\Questions\QuestionEvaluator;
use App\Discussion\Values\QuestionDefinition;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;

/**
 * Answers a question off the request: at full study size (4,608 runs) an answer reads each
 * run on its own and takes tens of seconds. The editor shows the last answer from the cache
 * and starts this job only when the user asks for a new one (the "Evaluate" button).
 */
class EvaluateQuestion implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    /** A failed evaluation is asked for again by hand, never retried on its own. */
    public int $tries = 1;

    public int $timeout = 600;

    /** @param  array<string, mixed>  $definition  QuestionDefinition::toArray(), as the editor held it when asked */
    public function __construct(public int $questionId, public int $userId, public array $definition) {}

    /** The last answer of a question for a viewer: ['definition' => array, 'result' => QuestionResult, 'at' => Carbon]. */
    public static function cacheKey(int $questionId, int $userId): string
    {
        return "question-result.{$questionId}.{$userId}";
    }

    /** Set while a job for this question and viewer waits or runs; expires so a lost job cannot block the page for good. */
    public static function pendingKey(int $questionId, int $userId): string
    {
        return self::cacheKey($questionId, $userId).'.pending';
    }

    public static function start(int $questionId, int $userId, array $definition): void
    {
        Cache::put(self::pendingKey($questionId, $userId), true, now()->addMinutes(15));
        self::dispatch($questionId, $userId, $definition);
    }

    public function handle(QuestionEvaluator $evaluator): void
    {
        $result = $evaluator->evaluate(User::findOrFail($this->userId), QuestionDefinition::fromArray($this->definition));

        Cache::forever(self::cacheKey($this->questionId, $this->userId), ['definition' => $this->definition, 'result' => $result, 'at' => now()]);
        Cache::forget(self::pendingKey($this->questionId, $this->userId));
    }

    public function failed(): void
    {
        Cache::forget(self::pendingKey($this->questionId, $this->userId));
    }
}

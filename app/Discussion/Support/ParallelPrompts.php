<?php

namespace App\Discussion\Support;

use App\Discussion\PromptTaskFailed;
use App\Discussion\TransientFailure;
use App\Discussion\Values\ChildFailure;
use Closure;
use Illuminate\Support\Facades\Concurrency;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Process\Exception\ProcessStartFailedException;
use Throwable;

/**
 * Runs prompts concurrently, since the SDK has no batch API. Tasks are static closures
 * capturing scalars; failures throw as PromptTaskFailed on every path.
 */
class ParallelPrompts
{
    /**
     * Whatever a task returns must survive serialisation: a Completion for an agent
     * call -- scalars, never an SDK response object.
     *
     * @template T
     *
     * @param  array<array-key, Closure(): T>  $tasks
     * @return array<array-key, T>
     *
     * @throws PromptTaskFailed for the first task that failed
     */
    public function run(array $tasks): array
    {
        $guarded = array_map(self::guarded(...), $tasks);
        $outcomes = $this->runGuarded(array_values($guarded));
        $results = array_combine(array_keys($tasks), $outcomes);

        foreach ($results as $result) {
            if ($result instanceof ChildFailure) {
                throw $result->toException();
            }
        }

        return $results;
    }

    /**
     * The task, failing as a value. Built in a static method so the wrapper binds
     * no $this; SerializableClosure carries the captured task closure along.
     *
     * @template T
     *
     * @param  Closure(): T  $task
     * @return Closure(): (T|ChildFailure)
     */
    public static function guarded(Closure $task): Closure
    {
        return static function () use ($task) {
            try {
                return $task();
            } catch (Throwable $e) {
                // The child's trace would otherwise be lost: only scalars cross back.
                if (! TransientFailure::is($e)) {
                    report($e);
                }

                return ChildFailure::of($e);
            }
        };
    }

    /**
     * @param  list<Closure(): mixed>  $tasks
     * @return list<mixed>
     */
    private function runGuarded(array $tasks): array
    {
        if (count($tasks) <= 1) {
            return array_map(fn (Closure $task) => $task(), $tasks);
        }

        try {
            // Concurrency::run returns a list in task order.
            return array_values(Concurrency::run($tasks));
        } catch (ProcessStartFailedException $e) {
            return $this->oneAfterAnother($tasks, $e);
        }
    }

    /**
     * Sequential fallback when no child process starts, e.g. a prompt argument that exceeds the
     * kernel limit. Slower, same results.
     *
     * @template T
     *
     * @param  list<Closure(): T>  $tasks
     * @return list<T>
     */
    private function oneAfterAnother(array $tasks, ProcessStartFailedException $reason): array
    {
        Log::warning('ParallelPrompts could not start a child process and ran the prompts one after another.', [
            'tasks' => count($tasks),
            'reason' => $reason->getMessage(),
        ]);

        return array_map(fn (Closure $task) => $task(), $tasks);
    }
}

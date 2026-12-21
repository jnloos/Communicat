<?php

namespace App\Discussion;

use App\Discussion\Values\ChildFailure;
use RuntimeException;

/**
 * A failed ParallelPrompts task. Carries class, HTTP status and the transient flag, so the real
 * cause survives the child process.
 */
class PromptTaskFailed extends RuntimeException
{
    public function __construct(public readonly ChildFailure $failure)
    {
        parent::__construct($failure->describe());
    }
}

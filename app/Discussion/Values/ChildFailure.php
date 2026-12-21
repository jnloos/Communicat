<?php

namespace App\Discussion\Values;

use App\Discussion\AbortsRun;
use App\Discussion\ErrorText;
use App\Discussion\PromptTaskAborted;
use App\Discussion\PromptTaskFailed;
use App\Discussion\TransientFailure;
use Illuminate\Http\Client\RequestException;
use Throwable;

/**
 * A failed ParallelPrompts task as a value, classified where the real exception exists.
 * ProcessDriver rebuilds child exceptions from class and message only.
 */
final readonly class ChildFailure
{
    public function __construct(
        public string $class,
        public string $message,
        public ?int $status,
        public bool $transient,
        public bool $abortsRun,
        public ?string $origin = null,
    ) {}

    public static function of(Throwable $e): self
    {
        return new self(
            class: $e::class,
            message: ErrorText::of($e),
            status: $e instanceof RequestException ? $e->response->status() : null,
            transient: TransientFailure::is($e),
            abortsRun: $e instanceof AbortsRun,
            origin: basename($e->getFile()).':'.$e->getLine(),
        );
    }

    public function toException(): PromptTaskFailed
    {
        return $this->abortsRun ? new PromptTaskAborted($this) : new PromptTaskFailed($this);
    }

    /** "RequestException (HTTP 500): …", what job_logs.error shows after the exception's own class. */
    public function describe(): string
    {
        $status = $this->status === null ? '' : " (HTTP {$this->status})";

        $origin = $this->origin === null ? '' : " [at {$this->origin}]";

        return class_basename($this->class).$status.': '.$this->message.$origin;
    }
}

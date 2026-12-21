<?php

namespace App\Discussion\Values;

/**
 * One model answer, kept narrow because it crosses the process boundary. A null reasoningTokens
 * means not reported, not zero.
 */
final readonly class Completion
{
    public function __construct(
        public string $text,
        public string $reasoning,
        public int $inputTokens,
        public int $outputTokens,
        public ?int $reasoningTokens,
        /**
         * The decoded answer when the agent declared a schema, empty otherwise.
         * An array survives the process boundary; a response object would not.
         *
         * @var array<string, mixed>
         */
        public array $structured = [],
    ) {}

    /**
     * A trimmed text field of the structured answer, '' when missing or not a string. Providers
     * do not always enforce the schema, so callers fall back instead of throwing.
     */
    public function field(string $key): string
    {
        $value = $this->structured[$key] ?? null;

        return is_string($value) ? trim($value) : '';
    }
}

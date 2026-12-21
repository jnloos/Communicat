<?php

namespace App\Discussion\Values;

use Illuminate\Contracts\Support\Arrayable;

/**
 * One run's two primary measures side by side: turn share and conversation share. Lengths are
 * words, never model tokens.
 */
/** @implements Arrayable<string, array<mixed>> */
final readonly class ShareReport implements Arrayable
{
    /**
     * @param  list<SpeakerShare>  $speakers  ordered by seat, so a participant keeps
     *                                        the same colour across both charts
     * @param  float  $giniCeiling  the largest coefficient this group size can reach,
     *                              (n-1)/n — a bare coefficient is unreadable without it
     */
    public function __construct(
        public array $speakers,
        public int $spokenTurns,
        /** Turns that failed without speaking, reported as a failure rate (Campedelli2024). */
        public int $failedTurns,
        public int $totalWords,
        public float $turnGini,
        public float $wordGini,
        public float $giniCeiling,
    ) {}

    /** A report for a run that has not started; keeps six zeroes out of the caller. */
    public static function empty(): self
    {
        return new self(speakers: [], spokenTurns: 0, failedTurns: 0, totalWords: 0, turnGini: 0.0, wordGini: 0.0, giniCeiling: 0.0);
    }

    public function isEmpty(): bool
    {
        return $this->spokenTurns === 0;
    }

    /**
     * The run's totals and one entry per speaker, coefficients rounded to six
     * places like the shares.
     *
     * @return array{run: array<string, int|float>, speakers: list<array<string, int|float|string|null>>}
     */
    public function toArray(): array
    {
        return [
            'run' => [
                'turns_spoken' => $this->spokenTurns,
                'turns_failed_without_speaking' => $this->failedTurns,
                'words_total' => $this->totalWords,
                'gini_turns' => round($this->turnGini, 6),
                'gini_words' => round($this->wordGini, 6),
                'gini_ceiling' => round($this->giniCeiling, 6),
            ],
            'speakers' => array_map(fn (SpeakerShare $speaker) => $speaker->toArray(), $this->speakers),
        ];
    }
}

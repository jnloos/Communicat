<?php

namespace App\Discussion\Values;

/**
 * A turn's summed tokens for one figure; a call that did not report it is null, never 0.
 * exact() returns only a complete sum.
 */
final readonly class TokenTotal
{
    public function __construct(
        /** Sum over the calls that reported; null when none did. */
        public ?int $sum,
        /** Whether every call of the turn reported the figure. */
        public bool $complete,
    ) {}

    /** @param  iterable<?int>  $counts  one entry per call */
    public static function of(iterable $counts): self
    {
        $sum = null;
        $complete = true;

        foreach ($counts as $count) {
            if ($count === null) {
                $complete = false;
            } else {
                $sum = ($sum ?? 0) + $count;
            }
        }

        return new self($sum, $complete && $sum !== null);
    }

    /** The sum only when it is complete: what an analysis may read as the turn's count. */
    public function exact(): ?int
    {
        return $this->complete ? $this->sum : null;
    }
}

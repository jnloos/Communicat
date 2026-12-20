<?php

namespace App\Services\Study\Planning;

/**
 * Thesis study, see docs/study.md.
 *
 * One tag category a run or persona uses: its name (matched like everywhere else, TagNames) and, when the study
 * knows it, every value in the order they are created in. null: the values the plan uses, naturally sorted.
 * A tag value a run carries must be one of a given list.
 */
final readonly class TagSpec
{
    /** @param  list<string>|null  $values */
    public function __construct(public string $name, public ?array $values = null) {}

    /**
     * The category named by config('study.tags.{$key}'): study, batch, pipeline.
     *
     * @param  list<string>|null  $values
     */
    public static function configured(string $key, ?array $values = null): self
    {
        return new self(config("study.tags.{$key}"), $values);
    }
}

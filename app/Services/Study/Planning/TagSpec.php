<?php

namespace App\Services\Study\Planning;

/**
 * A tag category of a run or persona: name, plus its values in creation order when known. null values: the plan's
 * values, naturally sorted.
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

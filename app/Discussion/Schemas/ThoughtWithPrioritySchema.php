<?php

namespace App\Discussion\Schemas;

use Illuminate\Contracts\JsonSchema\JsonSchema;

/**
 * Thought plus a bid, for the Score pipeline. The bid stays nullable so HighestBidSelector can
 * record a missing bid instead of a hidden default.
 */
class ThoughtWithPrioritySchema implements ResponseSchema
{
    public const LOWEST = 0;

    public const HIGHEST = 9;

    public function fields(JsonSchema $schema): array
    {
        return [
            'thought' => $schema->string()
                ->description('Your updated short-term memory: one running thought, at most six sentences, no greeting and no contribution.')
                ->required(),

            'priority' => $schema->integer()
                ->min(self::LOWEST)
                ->max(self::HIGHEST)
                ->description(sprintf(
                    'How urgently you need the floor now: %d if you would rather listen, %d if you must speak now. The number alone, no reasoning.',
                    self::LOWEST,
                    self::HIGHEST,
                ))
                ->required(),
        ];
    }
}

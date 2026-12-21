<?php

namespace App\Discussion\Schemas;

use Illuminate\Contracts\JsonSchema\JsonSchema;

/**
 * The blind judge's pick: a draft letter and why. Letters are a closed list, so every answer
 * resolves to a drafter.
 */
class DraftChoiceSchema implements ResponseSchema
{
    /** @param  list<string>  $labels  the labels that may be picked, e.g. ['A', 'B', 'C'] */
    public function __construct(private readonly array $labels) {}

    public function fields(JsonSchema $schema): array
    {
        return [
            'label' => $schema->string()
                ->description('The label of the chosen draft, for example A.')
                ->enum($this->labels)
                ->required(),

            'reasoning' => $schema->string()
                ->description('Why this draft, in one or two sentences. Not shown to anyone in the discussion.')
                ->required(),
        ];
    }
}

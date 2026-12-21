<?php

namespace App\Discussion\Schemas;

use Illuminate\Contracts\JsonSchema\JsonSchema;

/**
 * The public contribution and its addressee. No further fields: the contribution is the
 * measured text, and extra asks would change it.
 */
class ContributionSchema implements ResponseSchema
{
    public function fields(JsonSchema $schema): array
    {
        return [
            'contribution' => $schema->string()
                ->description('Your visible contribution: plain prose, participants addressed by name, never by token. No labels, no headings.')
                ->required(),

            'addressee' => $schema->string()
                ->description('The token of the expert your contribution speaks to, for example S2 — or null when you address the group.')
                ->nullable()
                ->required(),
        ];
    }
}

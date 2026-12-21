<?php

namespace App\Discussion\Schemas;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;

/**
 * Shape of one kind of model answer. Stages name it by class, because only scalars cross the
 * ParallelPrompts process boundary.
 */
interface ResponseSchema
{
    /** @return array<string, Type> */
    public function fields(JsonSchema $schema): array;
}

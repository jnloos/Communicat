<?php

namespace App\Models;

use RuntimeException;

/**
 * Thrown when a persona a started run read would change; create a new persona instead.
 */
class PersonaLocked extends RuntimeException
{
    public static function for(Expert $expert): self
    {
        return new self("Expert {$expert->id} ({$expert->name}) is used by a started run and cannot be changed or deleted; create a new persona instead.");
    }
}

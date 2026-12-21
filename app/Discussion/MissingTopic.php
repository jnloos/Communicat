<?php

namespace App\Discussion;

use App\Models\Project;
use RuntimeException;

/**
 * The description is every prompt's topic. The title would reveal the cell's condition, so it
 * is no fallback.
 */
class MissingTopic extends RuntimeException
{
    public static function in(Project $project): self
    {
        return new self("Project {$project->id} has no description, so its agents have no topic. Give it one before running it.");
    }
}

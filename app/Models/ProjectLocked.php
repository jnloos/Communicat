<?php

namespace App\Models;

use RuntimeException;

/**
 * A project whose run has started (run_config is set): its description is the topic
 * every prompt reads, and run_config.topic recorded it at the first turn. Changing it
 * would make the run's prompts disagree with that record.
 */
class ProjectLocked extends RuntimeException
{
    public static function for(Project $project): self
    {
        return new self("Project {$project->id} has a started run; its description is the run's topic and cannot be changed.");
    }
}

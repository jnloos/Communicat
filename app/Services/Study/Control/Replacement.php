<?php

namespace App\Services\Study\Control;

use App\Models\Project;

/** What ReplaceRun wrote: the new project and its run key (`…:a2`). */
final readonly class Replacement
{
    public function __construct(public Project $project, public string $key, public int $attempt) {}
}

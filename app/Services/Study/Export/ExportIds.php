<?php

namespace App\Services\Study\Export;

use App\Models\StudyPersona;
use App\Models\StudyRun;

/** The study's stable uuids by project and expert id, read once per export; null where the study has none. */
final class ExportIds
{
    /**
     * @param  array<int, string>  $runs  project id => uuid
     * @param  array<int, string>  $experts  expert id => uuid
     */
    public function __construct(private readonly array $runs, private readonly array $experts) {}

    public static function load(): self
    {
        return new self(StudyRun::pluck('uuid', 'project_id')->all(), StudyPersona::pluck('uuid', 'expert_id')->all());
    }

    public function run(?int $projectId): ?string
    {
        return $projectId === null ? null : ($this->runs[$projectId] ?? null);
    }

    public function expert(?int $expertId): ?string
    {
        return $expertId === null ? null : ($this->experts[$expertId] ?? null);
    }
}

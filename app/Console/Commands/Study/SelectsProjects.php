<?php

namespace App\Console\Commands\Study;

use App\Models\Project;
use App\Models\ProjectGroup;
use Illuminate\Support\Collection;

/** The project ids and `--group=` option of the study commands that act on named runs. */
trait SelectsProjects
{
    /**
     * @param  array<array-key, mixed>  $ids  project ids as the command read them (argument or option)
     * @return Collection<int, Project>|null
     */
    private function projects(array $ids): ?Collection
    {
        $ids = array_map('intval', $ids);
        $groupId = $this->option('group');

        if ($ids === [] && $groupId === null) {
            $this->error('Name project ids or a --group.');

            return null;
        }

        $projects = Project::whereKey($ids)->get();

        if ($projects->count() !== count(array_unique($ids))) {
            $this->error('Unknown project id: '.implode(', ', array_diff($ids, $projects->modelKeys())));

            return null;
        }

        if ($groupId !== null) {
            $group = ProjectGroup::find($groupId);

            if ($group === null) {
                $this->error("Unknown group {$groupId}.");

                return null;
            }

            $projects = $projects->merge($group->projects()->get());
        }

        return $projects->unique('id')->sortBy('id')->values();
    }
}

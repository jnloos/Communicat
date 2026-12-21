<?php

namespace App\Policies;

use App\Models\Project;
use App\Models\User;

/**
 * Contributors read, follow and export a project; only the owner changes, deletes and casts it.
 * scopeAccessibleBy() is view() as a query.
 */
class ProjectPolicy
{
    public function view(User $user, Project $project): bool
    {
        return $project->hasContributor($user);
    }

    public function create(User $user): bool
    {
        return ! config('study.lock_ui');
    }

    public function update(User $user, Project $project): bool
    {
        return $project->isOwner($user) && ! config('study.lock_ui');
    }

    public function delete(User $user, Project $project): bool
    {
        return $this->update($user, $project);
    }

    /** Seating experts and inviting users is part of setting up the run. */
    public function manageContributors(User $user, Project $project): bool
    {
        return $this->update($user, $project);
    }

    /** An invited contributor may leave; the owner cannot leave their own project. */
    public function leave(User $user, Project $project): bool
    {
        return ! $project->isOwner($user) && ! config('study.lock_ui');
    }
}

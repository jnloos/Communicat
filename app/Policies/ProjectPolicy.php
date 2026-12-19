<?php

namespace App\Policies;

use App\Models\Project;
use App\Models\User;

/**
 * Who may do what with a project. Everyone with a part in it (owner or
 * invited contributor) reads it, follows its channel and exports it; the
 * owner alone changes, deletes and casts it. Project::scopeAccessibleBy() is
 * view() as a query. While the study runs (STUDY_MODULE), projects come from
 * study:plan alone: nobody creates, changes or deletes one in the browser.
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
        return ! $project->isOwner($user);
    }
}

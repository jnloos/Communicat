<?php

namespace App\Policies;

use App\Models\Expert;
use App\Models\User;

/**
 * Everyone reads personas; only admins write them, and nobody changes a locked one (Expert::isLocked()).
 * Console and bundle import bypass this policy; the model enforces the lock.
 */
class ExpertPolicy
{
    public function viewAny(User $user): bool
    {
        return true;
    }

    public function view(User $user, Expert $expert): bool
    {
        return true;
    }

    public function create(User $user): bool
    {
        return (bool) $user->is_admin && ! config('study.lock_ui');
    }

    public function update(User $user, Expert $expert): bool
    {
        return (bool) $user->is_admin && ! $expert->isLocked() && ! config('study.lock_ui');
    }

    public function delete(User $user, Expert $expert): bool
    {
        return (bool) $user->is_admin && ! $expert->isLocked() && ! config('study.lock_ui');
    }

    public function updateTags(User $user, Expert $expert): bool
    {
        return (bool) $user->is_admin && ! config('study.lock_ui');
    }
}

<?php

namespace App\Providers;

use App\Models\User;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

/**
 * The one gate that belongs to no model; everything else lives in App\Policies.
 */
class AuthServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        Gate::define('admin', function (User $user) {
            return $user->is_admin;
        });
    }
}

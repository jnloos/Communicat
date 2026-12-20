<?php

namespace App\Livewire\Settings;

use App\Services\Backup\DatabaseBackup;
use Illuminate\Support\Facades\Gate;
use Livewire\Component;

/**
 * Settings → Backups: the backup:run copies, newest first, each one a download. Admins only, checked in
 * boot() so it covers every request, not only the route's first one.
 */
class Backups extends Component
{
    public function boot(): void
    {
        Gate::authorize('admin');
    }

    public function render(): mixed
    {
        return view('livewire.settings.backups', ['backups' => DatabaseBackup::list()])->title(__('backup.heading'));
    }
}

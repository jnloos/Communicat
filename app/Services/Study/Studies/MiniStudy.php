<?php

namespace App\Services\Study\Studies;

use App\Livewire\Study\MiniStudyDashboard;

/**
 * 2x2 status-only study on the main study's scenarios and names, block 1 only (4 status cells x 3 pipelines). Names,
 * seats and run titles are its own.
 */
class MiniStudy extends MainStudy
{
    public function name(): string
    {
        return 'mini';
    }

    public function blocks(): array
    {
        return [1];
    }

    public function dashboard(): string
    {
        return MiniStudyDashboard::class;
    }
}

<?php

namespace App\Models;

use App\Models\Concerns\HasPosition;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * A drawer in one user's sidebar, not a property of the project: each reader files a shared project.
 * Ordered among its owner's groups (HasPosition).
 */
class ProjectGroup extends Model
{
    use HasFactory, HasPosition;

    protected $fillable = ['user_id', 'name', 'position'];

    /** A group is ordered among its owner's groups only. */
    protected function siblings(): Builder
    {
        return static::query()->where('user_id', $this->user_id);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Projects the owner filed here. project_group_id is only written on the owner's own pivot row,
     * so no contributor filter is needed.
     */
    public function projects(): BelongsToMany
    {
        return $this->belongsToMany(Project::class, 'project_contributors', 'project_group_id', 'project_id')
            ->orderByDesc('projects.updated_at');
    }
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Thesis study, see docs/study.md.
 *
 * The planned identity of a project: the content-derived uuid that makes planning idempotent.
 */
class StudyRun extends Model
{
    protected $fillable = ['project_id', 'uuid'];
}

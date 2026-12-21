<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Thesis study, see docs/study.md.
 *
 * The planned identity of an expert: the content-derived uuid that makes planning idempotent.
 */
class StudyPersona extends Model
{
    protected $fillable = ['expert_id', 'uuid'];
}

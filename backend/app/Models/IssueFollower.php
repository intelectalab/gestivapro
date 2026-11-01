<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToOrg;
use Illuminate\Database\Eloquent\Model;

/** Persona que sigue una incidencia (recibe avisos de sus cambios). */
class IssueFollower extends Model
{
    use BelongsToOrg;

    public $timestamps = false;

    protected $fillable = ['issue_id', 'user_id'];

    protected function casts(): array
    {
        return [];
    }
}

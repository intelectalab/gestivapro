<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToOrg;
use Illuminate\Database\Eloquent\Model;

/** Equipo de trabajo de la organización. */
class Team extends Model
{
    use BelongsToOrg;

    protected $fillable = ['name', 'description', 'created_by'];

    protected function casts(): array
    {
        return [];
    }
}

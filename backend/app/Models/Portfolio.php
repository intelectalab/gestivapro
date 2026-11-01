<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToOrg;
use Illuminate\Database\Eloquent\Model;

/** Grupo de proyectos con su salud general. */
class Portfolio extends Model
{
    use BelongsToOrg;

    protected $fillable = ['name', 'description', 'created_by'];

    protected function casts(): array
    {
        return [];
    }
}

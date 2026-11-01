<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToOrg;
use Illuminate\Database\Eloquent\Model;

/** Tipo de incidencia de la organización (Historia, Tarea, Bug…). */
class IssueType extends Model
{
    use BelongsToOrg;

    protected $fillable = ['key', 'name', 'color', 'active', 'position'];

    protected function casts(): array
    {
        return ['active' => 'boolean'];
    }
}

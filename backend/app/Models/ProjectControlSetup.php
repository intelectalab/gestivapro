<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToOrg;
use Illuminate\Database\Eloquent\Model;

/** S31 (PEN-01): norma, nivel y perfiles por tecnología de la matriz de controles del proyecto. */
class ProjectControlSetup extends Model
{
    use BelongsToOrg;

    protected $fillable = ['project_id', 'standard_id', 'level', 'profiles', 'updated_by'];

    protected function casts(): array
    {
        return ['profiles' => 'array'];
    }
}

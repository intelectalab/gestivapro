<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToOrg;
use Illuminate\Database\Eloquent\Model;

/** S34b (ARQ-01, RN-169): ruta del repositorio que exige revisión de diseño cuando un PR la toca. */
class SensitivePath extends Model
{
    use BelongsToOrg;

    public const UPDATED_AT = null;

    protected $fillable = ['project_id', 'path_glob', 'reason', 'created_by'];
}

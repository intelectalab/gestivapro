<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToOrg;
use Illuminate\Database\Eloquent\Model;

/** Amenaza del modelo STRIDE con el control que la mitiga y el riesgo que queda. */
class Threat extends Model
{
    use BelongsToOrg;

    protected $fillable = ['model_id', 'category', 'threat', 'control', 'residual', 'sort'];
}

<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToOrg;
use Illuminate\Database\Eloquent\Model;

/** Filtro de incidencias guardado (personal o compartido con la organización). */
class SavedFilter extends Model
{
    use BelongsToOrg;

    protected $fillable = ['user_id', 'name', 'shared', 'query'];

    protected function casts(): array
    {
        return ['shared' => 'boolean', 'query' => 'array'];
    }
}

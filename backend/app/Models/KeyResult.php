<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToOrg;
use Illuminate\Database\Eloquent\Model;

/** Resultado clave de un objetivo: manual (valor escrito) o automático (medida calculada). */
class KeyResult extends Model
{
    use BelongsToOrg;

    protected $fillable = ['objective_id', 'title', 'kind', 'metric', 'target', 'current', 'unit', 'position'];

    protected function casts(): array
    {
        return ['target' => 'float', 'current' => 'float'];
    }
}

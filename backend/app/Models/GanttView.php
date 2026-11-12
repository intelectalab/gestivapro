<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToOrg;
use Illuminate\Database\Eloquent\Model;

/** S33 (GAN-06, RN-138): vista guardada del cronograma (escala, filtros, columnas, línea base), personal o compartida. */
class GanttView extends Model
{
    use BelongsToOrg;

    protected $fillable = ['project_id', 'user_id', 'name', 'shared', 'config'];

    protected function casts(): array
    {
        return ['shared' => 'boolean', 'config' => 'array'];
    }
}

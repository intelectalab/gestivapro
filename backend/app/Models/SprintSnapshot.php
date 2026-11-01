<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToOrg;
use Illuminate\Database\Eloquent\Model;

/** Foto diaria de un sprint activo: puntos totales y terminados (para el burndown). */
class SprintSnapshot extends Model
{
    use BelongsToOrg;

    public $timestamps = false;

    protected $fillable = ['sprint_id', 'day', 'total_points', 'done_points', 'issues'];

    protected function casts(): array
    {
        return ['day' => 'date'];
    }
}

<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToOrg;
use Illuminate\Database\Eloquent\Model;

/** Cambio en el inventario de un activo: componente agregado, quitado o actualizado. */
class SbomChange extends Model
{
    use BelongsToOrg;

    public $timestamps = false;

    protected $fillable = ['asset_id', 'job_id', 'change', 'name', 'from_version', 'to_version', 'created_at'];

    protected function casts(): array
    {
        return ['created_at' => 'datetime'];
    }
}

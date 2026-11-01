<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToOrg;
use Illuminate\Database\Eloquent\Model;

/** Entrega forzada: una versión que pasó con puntos pendientes, con el motivo y quién lo decidió. */
class DeliveryOverride extends Model
{
    use BelongsToOrg;

    public $timestamps = false;

    protected $fillable = ['project_id', 'version_id', 'reason', 'pending', 'user_id', 'user_name', 'created_at'];

    protected function casts(): array
    {
        return ['pending' => 'array', 'created_at' => 'datetime'];
    }
}

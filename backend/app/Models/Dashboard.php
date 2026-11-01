<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToOrg;
use Illuminate\Database\Eloquent\Model;

/** Dashboard de una persona (widgets en orden); compartido = la organización lo ve en solo lectura, cada quien con sus datos. */
class Dashboard extends Model
{
    use BelongsToOrg;

    protected $fillable = ['user_id', 'name', 'shared', 'widgets', 'position'];

    protected function casts(): array
    {
        return ['shared' => 'boolean', 'widgets' => 'array'];
    }
}

<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToOrg;
use Illuminate\Database\Eloquent\Model;

/** Texto propio de la organización para un correo del sistema. */
class EmailTemplate extends Model
{
    use BelongsToOrg;

    protected $fillable = ['key', 'subject', 'body', 'updated_by'];

    protected function casts(): array
    {
        return [];
    }
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Código de 6 dígitos enviado por correo para completar el ingreso. Solo se guarda su hash. */
class EmailLoginCode extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['user_id', 'code_hash', 'attempts', 'expires_at', 'used_at'];

    protected function casts(): array
    {
        return ['expires_at' => 'datetime', 'used_at' => 'datetime'];
    }
}

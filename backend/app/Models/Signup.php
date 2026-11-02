<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Registro público por confirmar (S14-1): la organización se crea recién cuando la persona confirma su correo. */
class Signup extends Model
{
    protected $fillable = ['token_hash', 'ruc', 'business_name', 'name', 'email', 'password_hash', 'accepted', 'ip', 'expires_at', 'confirmed_at', 'org_id'];

    protected $hidden = ['token_hash', 'password_hash'];

    protected function casts(): array
    {
        return ['accepted' => 'array', 'expires_at' => 'datetime', 'confirmed_at' => 'datetime'];
    }
}

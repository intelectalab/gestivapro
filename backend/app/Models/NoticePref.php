<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToOrg;
use Illuminate\Database\Eloquent\Model;

/** Preferencias de aviso de una persona en la organización: qué tipos no quiere por correo. */
class NoticePref extends Model
{
    use BelongsToOrg;

    protected $fillable = ['user_id', 'email_off'];

    protected function casts(): array
    {
        return ['email_off' => 'array'];
    }
}

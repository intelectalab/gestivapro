<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Intento de ingreso (correcto o fallido), para el bloqueo y la revisión de seguridad. */
class LoginAttempt extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['email', 'user_id', 'ip', 'success', 'reason'];

    protected function casts(): array
    {
        return ['success' => 'boolean'];
    }
}

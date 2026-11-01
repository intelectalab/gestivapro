<?php

namespace App\Support\Auth;

use Illuminate\Support\Facades\DB;

/**
 * Cierra sesiones abiertas de una persona (las sesiones viven en la tabla sessions).
 * Se usa al cambiar o restablecer la contraseña y al suspender una cuenta.
 */
class Sessions
{
    public static function closeAll(int $userId, ?string $except = null): int
    {
        return DB::table('sessions')
            ->where('user_id', $userId)
            ->when($except, fn ($q) => $q->where('id', '!=', $except))
            ->delete();
    }
}

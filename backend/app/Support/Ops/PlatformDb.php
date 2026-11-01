<?php

namespace App\Support\Ops;

use App\Support\Tenancy\OrgContext;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;

/**
 * Lectura de datos de todas las organizaciones para las pantallas de Plataforma (S9-1).
 * Usa un usuario de base aparte, `tfa_platform`, que salta la separación por organización pero es de
 * SOLO LECTURA (la base rechaza cualquier cambio). Si no está configurado, cae en la conexión normal
 * en modo sistema (como hasta S8) para no dejar la plataforma sin pantallas.
 */
class PlatformDb
{
    public static function configured(): bool
    {
        return (string) config('database.connections.platform.username') !== '' && (string) config('database.connections.platform.password') !== '';
    }

    /**
     * @template T
     *
     * @param  callable(ConnectionInterface): T  $read
     * @return T
     */
    public static function read(callable $read): mixed
    {
        if (self::configured()) {
            return $read(DB::connection('platform'));
        }

        return app(OrgContext::class)->runAsSystem(fn () => $read(DB::connection()));
    }
}

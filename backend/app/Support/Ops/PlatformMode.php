<?php

namespace App\Support\Ops;

use Illuminate\Support\Facades\DB;

/**
 * S46 (OPI-01) · Modo de la instalación: «saas» (se vende) o «interna» (la empresa supervisa sus propios
 * proyectos, DN-14). En modo interna lo comercial se apaga y sus rutas responden 404 (RN-238), pero no se
 * borra nada: al volver a «saas» todo aparece igual. Sin el ajuste guardado vale «saas», así migrar no
 * cambia nada.
 */
class PlatformMode
{
    public const SETTING = 'platform_mode';

    public const INTERNAL = 'interna';

    public const SAAS = 'saas';

    public const MODES = [self::INTERNAL => 'Uso interno', self::SAAS => 'SaaS (venta a clientes)'];

    /** Segundos que se recuerda el modo dentro de un mismo proceso (los trabajadores de cola viven más que un pedido). */
    private const MEMO_SECONDS = 30;

    /** @var array{mode: string, at: float}|null */
    private static ?array $memo = null;

    public static function mode(): string
    {
        if (self::$memo !== null && microtime(true) - self::$memo['at'] < self::MEMO_SECONDS) {
            return self::$memo['mode'];
        }
        $value = json_decode((string) DB::table('platform_settings')->where('key', self::SETTING)->value('value'), true) ?: [];
        $mode = in_array($value['mode'] ?? null, array_keys(self::MODES), true) ? $value['mode'] : self::SAAS;
        self::$memo = ['mode' => $mode, 'at' => microtime(true)];

        return $mode;
    }

    public static function isInternal(): bool
    {
        return self::mode() === self::INTERNAL;
    }

    public static function set(string $mode, ?int $userId): void
    {
        DB::table('platform_settings')->updateOrInsert(['key' => self::SETTING], ['value' => json_encode(['mode' => $mode]), 'updated_by' => $userId, 'updated_at' => now()]);
        self::forget();
    }

    /** Olvida el modo recordado (tras cambiarlo, o en las pruebas). */
    public static function forget(): void
    {
        self::$memo = null;
    }
}

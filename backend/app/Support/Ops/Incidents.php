<?php

namespace App\Support\Ops;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\IpUtils;
use Throwable;

/**
 * Incidentes de la instalación (S9-3) e IP bloqueadas a mano (S9-5).
 * Un incidente repetido el mismo día suma su contador en lugar de crear otra fila. Nunca rompe la
 * petición que lo registra (si la base falla, se ignora). Se conservan 180 días.
 */
class Incidents
{
    public const KINDS = [
        'ip_bloqueada' => 'IP bloqueada por intentos',
        'cuenta_bloqueada' => 'Cuenta bloqueada',
        'correo_fallido' => 'Correo que no salió',
        'runner_caido' => 'Runner sin conexión',
        'salud' => 'Falla del chequeo de salud',
        'error_repetido' => 'Error que se repite',
        'ip_manual' => 'IP bloqueada a mano',
    ];

    public const DAYS = 180;

    public static function record(string $kind, string $severity, string $detail, ?string $ip = null, ?string $orgId = null, ?string $key = null): void
    {
        try {
            $dedupe = hash('sha256', $kind.'|'.($key ?? $ip ?? $detail).'|'.now()->toDateString());
            $now = now();
            $updated = DB::table('platform_incidents')->where('dedupe', $dedupe)->update(['count' => DB::raw('count + 1'), 'last_at' => $now, 'detail' => mb_substr($detail, 0, 500)]);
            if (! $updated) {
                DB::table('platform_incidents')->insertOrIgnore(['kind' => $kind, 'severity' => $severity, 'ip' => $ip, 'org_id' => $orgId, 'detail' => mb_substr($detail, 0, 500), 'dedupe' => $dedupe, 'count' => 1, 'first_at' => $now, 'last_at' => $now]);
            }
        } catch (Throwable) {
            // Registrar un incidente nunca debe romper lo que se estaba haciendo.
        }
    }

    /** ¿Está bloqueada esta IP? (lista en caché 60 s) */
    public static function blocked(?string $ip): bool
    {
        if (! $ip) {
            return false;
        }
        try {
            $blocks = Cache::remember('tfa:ip-blocks', 60, fn () => DB::table('ip_blocks')->whereNull('lifted_at')->where(fn ($q) => $q->whereNull('until')->orWhere('until', '>', now()))->get(['cidr', 'until'])->map(fn ($b) => [$b->cidr, $b->until])->all());
        } catch (Throwable) {
            return false;
        }
        foreach ($blocks as [$cidr]) {
            if (IpUtils::checkIp($ip, $cidr)) {
                return true;
            }
        }

        return false;
    }

    public static function forgetBlocks(): void
    {
        Cache::forget('tfa:ip-blocks');
    }

    public static function purge(): int
    {
        return DB::table('platform_incidents')->where('last_at', '<', now()->subDays(self::DAYS))->delete();
    }
}

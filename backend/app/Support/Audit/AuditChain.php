<?php

namespace App\Support\Audit;

use App\Models\AuditLog;
use App\Support\Tenancy\OrgContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * S26 (TEC-10): la bitácora encadenada. Cada fila guarda la huella de la anterior de su cadena y la suya:
 * si alguien cambia o borra una fila por fuera del sistema, la cadena se rompe en ese punto.
 *  - Una cadena por organización («org:<id>») y otra de la plataforma («plataforma»).
 *  - Lo que había antes de S26 queda sellado detrás de un «ancla de inicio» (huella de todas esas filas).
 */
class AuditChain
{
    public const PLATFORM = 'plataforma';

    public const GENESIS = '0000000000000000000000000000000000000000000000000000000000000000';

    public function __construct(private readonly OrgContext $context) {}

    public static function keyFor(?string $orgId): string
    {
        return $orgId ? "org:{$orgId}" : self::PLATFORM;
    }

    /**
     * Agrega una fila a su cadena (con bloqueo por cadena: dos pedidos a la vez no toman el mismo número).
     *
     * @param  array<string, mixed>  $attributes
     */
    public function append(array $attributes): AuditLog
    {
        return DB::transaction(function () use ($attributes): AuditLog {
            $key = self::keyFor($attributes['org_id'] ?? null);
            DB::select('select pg_advisory_xact_lock(hashtext(?))', [$key]);
            $last = $this->context->runAsSystem(fn () => DB::table('audit_logs')->where('chain_key', $key)->orderByDesc('seq')->first(['seq', 'hash']));

            $row = new AuditLog;
            $row->forceFill($attributes + ['before' => null, 'after' => null]);
            $row->created_at = Carbon::now()->startOfSecond();
            $row->chain_key = $key;
            $row->seq = ($last->seq ?? 0) + 1;
            $row->prev_hash = $last->hash ?? self::GENESIS;
            $row->hash = self::hash($row);
            $row->save();

            return $row;
        });
    }

    /** Huella de una fila: depende de la anterior y de todo lo que dice la fila. */
    public static function hash(AuditLog $row): string
    {
        $created = $row->created_at instanceof \DateTimeInterface ? $row->created_at->format('Y-m-d H:i:s') : substr((string) $row->created_at, 0, 19);

        return hash('sha256', implode("\x1F", [
            $row->prev_hash,
            $row->seq,
            $row->chain_key,
            (string) $row->org_id,
            (string) $row->user_id,
            $row->action,
            (string) $row->subject_type,
            (string) $row->subject_id,
            $row->summary,
            self::canonical($row->before),
            self::canonical($row->after),
            (string) $row->ip,
            $created,
        ]));
    }

    /** JSON con las claves ordenadas: la base guarda jsonb y puede cambiar el orden. */
    public static function canonical(mixed $value): string
    {
        if ($value === null) {
            return '';
        }
        $sort = function (mixed $v) use (&$sort): mixed {
            if (! is_array($v)) {
                return $v;
            }
            if (! array_is_list($v)) {
                ksort($v, SORT_STRING);
            }

            return array_map($sort, $v);
        };

        return (string) json_encode($sort($value), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
    }

    /** Huella de las filas anteriores a la cadena (para el ancla de inicio). */
    public static function legacyDigest(?string $orgId, int $upToId): string
    {
        $digest = self::GENESIS;
        DB::table('audit_logs')->whereNull('chain_key')->where('id', '<=', $upToId)
            ->when($orgId, fn ($q) => $q->where('org_id', $orgId), fn ($q) => $q->whereNull('org_id'))
            ->orderBy('id')->chunk(500, function ($rows) use (&$digest): void {
                foreach ($rows as $r) {
                    $digest = hash('sha256', $digest."\x1F".implode("\x1F", [$r->id, $r->org_id, $r->user_id, $r->action, $r->subject_type, $r->subject_id, $r->summary,
                        self::canonical($r->before ? json_decode($r->before, true) : null), self::canonical($r->after ? json_decode($r->after, true) : null), $r->ip, substr((string) $r->created_at, 0, 19)]));
                }
            });

        return $digest;
    }

    /**
     * Revisa una cadena completa.
     *
     * @return array{chain: string, ok: bool, rows: int, broken_at: int|null, reason: string|null}
     */
    public function verify(string $key): array
    {
        return $this->context->runAsSystem(function () use ($key): array {
            $prev = self::GENESIS;
            $expected = 1;
            $count = 0;
            $broken = null;
            $reason = null;
            AuditLog::withoutGlobalScopes()->where('chain_key', $key)->orderBy('seq')->chunk(500, function ($rows) use (&$prev, &$expected, &$count, &$broken, &$reason): bool {
                foreach ($rows as $row) {
                    $count++;
                    $reason = match (true) {
                        $row->seq !== $expected => "Falta el registro número {$expected} de la cadena",
                        $row->prev_hash !== $prev => 'La huella anterior no coincide',
                        self::hash($row) !== $row->hash => 'El contenido del registro cambió',
                        $row->action === 'audit.chain_start' && ($row->after['legacy_digest'] ?? null) !== self::legacyDigest($row->org_id, (int) ($row->after['up_to_id'] ?? 0)) => 'Cambiaron los registros anteriores al inicio de la cadena',
                        default => null,
                    };
                    if ($reason) {
                        $broken = $row->id;

                        return false;
                    }
                    $prev = $row->hash;
                    $expected++;
                }

                return true;
            });

            return ['chain' => $key, 'ok' => $broken === null, 'rows' => $count, 'broken_at' => $broken, 'reason' => $reason];
        });
    }

    /**
     * Revisa todas las cadenas (plataforma y organizaciones).
     *
     * @return list<array{chain: string, ok: bool, rows: int, broken_at: int|null, reason: string|null}>
     */
    public function verifyAll(): array
    {
        $keys = $this->context->runAsSystem(fn () => DB::table('audit_logs')->whereNotNull('chain_key')->distinct()->pluck('chain_key')->all());

        return array_map(fn (string $k) => $this->verify($k), $keys);
    }
}

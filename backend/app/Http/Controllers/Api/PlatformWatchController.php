<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Audit\AuditLogger;
use App\Support\Ops\Incidents;
use App\Support\Ops\PlatformDb;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\HttpFoundation\Response;

/**
 * Plataforma (S9, solo superadministrador): actividad por organización (solo números), incidentes de la
 * instalación, IP bloqueadas a mano y bitácora global. Todo se lee con el usuario de base de solo lectura;
 * cada consulta a la bitácora global queda registrada.
 */
class PlatformWatchController extends Controller
{
    public function __construct(private readonly AuditLogger $audit) {}

    /** Uso de los últimos 30 días por organización: personas activas, incidencias, escaneos, espacio y último ingreso. */
    public function activity(): JsonResponse
    {
        $since = now()->subDays(30);
        $rows = PlatformDb::read(function (ConnectionInterface $db) use ($since) {
            $active = $db->table('memberships')->join('users', 'users.id', '=', 'memberships.user_id')->where('memberships.status', 'activa')->where('users.is_platform_admin', false)
                ->selectRaw('memberships.org_id, count(*) filter (where users.last_login_at >= ?) as active, count(*) as members, max(users.last_login_at) as last_login', [$since])->groupBy('memberships.org_id')->get()->keyBy('org_id');
            $issues = $db->table('issues')->where('created_at', '>=', $since)->selectRaw('org_id, count(*) as n')->groupBy('org_id')->pluck('n', 'org_id');
            $scans = $db->table('scan_jobs')->where('queued_at', '>=', $since)->selectRaw('org_id, count(*) as n')->groupBy('org_id')->pluck('n', 'org_id');
            $bytes = $db->table('files')->selectRaw('org_id, sum(bytes) as b')->groupBy('org_id')->pluck('b', 'org_id');

            return $db->table('organizations')->orderBy('name')->get(['id', 'name', 'kind', 'status'])->map(fn ($o) => [
                'id' => $o->id,
                'name' => $o->name,
                'kind' => $o->kind,
                'status' => $o->status,
                'members' => (int) ($active[$o->id]->members ?? 0),
                'active_users' => (int) ($active[$o->id]->active ?? 0),
                'issues_created' => (int) ($issues[$o->id] ?? 0),
                'scans' => (int) ($scans[$o->id] ?? 0),
                'storage_bytes' => (int) ($bytes[$o->id] ?? 0),
                'last_login' => isset($active[$o->id]->last_login) ? date(DATE_ATOM, strtotime($active[$o->id]->last_login)) : null,
            ])->values();
        });

        return response()->json(['data' => ['rows' => $rows, 'since' => $since->toDateString(), 'read_only' => PlatformDb::configured()]]);
    }

    public function incidents(Request $request): JsonResponse
    {
        $f = $request->validate(['kind' => ['nullable', Rule::in(array_keys(Incidents::KINDS))], 'severity' => ['nullable', Rule::in(['info', 'alerta', 'grave'])]]);
        $data = PlatformDb::read(function (ConnectionInterface $db) use ($f) {
            $names = $db->table('organizations')->pluck('name', 'id');
            $q = $db->table('platform_incidents')->orderByDesc('last_at')->limit(300);
            foreach (['kind', 'severity'] as $k) {
                if (! empty($f[$k])) {
                    $q->where($k, $f[$k]);
                }
            }

            return [
                'rows' => $q->get()->map(fn ($i) => ['id' => $i->id, 'kind' => $i->kind, 'kind_name' => Incidents::KINDS[$i->kind] ?? $i->kind, 'severity' => $i->severity, 'ip' => $i->ip, 'organization' => $i->org_id ? ($names[$i->org_id] ?? '—') : null, 'detail' => $i->detail, 'count' => (int) $i->count, 'first_at' => date(DATE_ATOM, strtotime($i->first_at)), 'last_at' => date(DATE_ATOM, strtotime($i->last_at))])->values(),
                'blocks' => $db->table('ip_blocks')->leftJoin('users', 'users.id', '=', 'ip_blocks.created_by')->whereNull('lifted_at')->where(fn ($w) => $w->whereNull('until')->orWhere('until', '>', now()))->orderByDesc('ip_blocks.id')
                    ->select(['ip_blocks.id', 'cidr', 'reason', 'until', 'ip_blocks.created_at'])->selectRaw(User::nameSql().' as by')->get()->map(fn ($b) => ['id' => $b->id, 'cidr' => $b->cidr, 'reason' => $b->reason, 'until' => $b->until ? date(DATE_ATOM, strtotime($b->until)) : null, 'by' => $b->by, 'at' => date(DATE_ATOM, strtotime($b->created_at))])->values(),
            ];
        });

        return response()->json(['data' => $data + ['kinds' => collect(Incidents::KINDS)->map(fn ($n, $k) => ['key' => $k, 'name' => $n])->values(), 'your_ip' => $request->ip()]]);
    }

    public function block(Request $request): JsonResponse
    {
        $data = $request->validate([
            'cidr' => ['required', 'string', 'max:50'],
            'duration' => ['required', Rule::in(['24h', '7d', 'indefinido'])],
            'reason' => ['required', 'string', 'min:5', 'max:255'],
        ], ['reason.required' => 'Escribe el motivo.', 'reason.min' => 'Explica el motivo (al menos 5 caracteres).']);
        $cidr = trim($data['cidr']);
        if (! $this->validCidr($cidr)) {
            return response()->json(['message' => 'Escribe una IP (190.12.3.4) o un rango (190.12.3.0/24).', 'errors' => ['cidr' => ['Escribe una IP (190.12.3.4) o un rango (190.12.3.0/24).']]], 422);
        }
        if (IpUtils::checkIp((string) $request->ip(), $cidr)) {
            return response()->json(['message' => 'Ese bloqueo incluye tu propia IP: te dejaría fuera.', 'errors' => ['cidr' => ['Ese bloqueo incluye tu propia IP: te dejaría fuera.']]], 422);
        }
        $until = match ($data['duration']) {
            '24h' => now()->addDay(), '7d' => now()->addDays(7), default => null
        };
        $id = DB::table('ip_blocks')->insertGetId(['cidr' => $cidr, 'reason' => $data['reason'], 'until' => $until, 'created_by' => $request->user()->id, 'created_at' => now()]);
        Incidents::forgetBlocks();
        Incidents::record('ip_manual', 'alerta', "Bloqueada a mano por {$request->user()->name}: {$data['reason']}", $cidr, null, 'manual:'.$id);
        $this->audit->record('platform.ip_block', "Bloqueó {$cidr} ".($until ? 'hasta el '.$until->format('d/m/Y H:i') : 'sin fecha de fin').": {$data['reason']}");

        return response()->json(['message' => "{$cidr} quedó bloqueada."], 201);
    }

    public function unblock(Request $request, int $block): JsonResponse
    {
        $row = DB::table('ip_blocks')->where('id', $block)->whereNull('lifted_at')->first();
        if (! $row) {
            return response()->json(['message' => 'Ese bloqueo no existe o ya se levantó.'], 404);
        }
        DB::table('ip_blocks')->where('id', $block)->update(['lifted_at' => now(), 'lifted_by' => $request->user()->id]);
        Incidents::forgetBlocks();
        $this->audit->record('platform.ip_unblock', "Desbloqueó {$row->cidr}");

        return response()->json(['message' => "{$row->cidr} ya no está bloqueada."]);
    }

    /** Bitácora de todas las organizaciones. Cada consulta queda registrada («quién miró qué»). */
    /** S26 (TEC-10): revisa todas las cadenas de la bitácora (plataforma y organizaciones). */
    public function verifyChains(): JsonResponse
    {
        Artisan::call('tfa:audit-verify');
        $result = json_decode((string) DB::table('platform_settings')->where('key', 'audit_chain')->value('value'), true) ?: [];
        $broken = count($result['broken'] ?? []);
        $this->audit->record('platform.audit_verify', 'Revisó la bitácora encadenada: '.($broken ? "{$broken} cadenas alteradas" : 'todas intactas'));

        return response()->json(['data' => $result, 'message' => $broken ? "{$broken} cadena(s) alterada(s). Revisa el detalle." : "Bitácora intacta: {$result['chains']} cadenas y {$result['rows']} registros revisados."], $broken ? 409 : 200);
    }

    public function audit(Request $request): JsonResponse|Response
    {
        $f = $request->validate([
            'org_id' => ['nullable', 'uuid'],
            'user' => ['nullable', 'string', 'max:100'],
            'action' => ['nullable', 'string', 'max:60'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'page' => ['nullable', 'integer', 'min:1'],
            'csv' => ['nullable', 'boolean'],
        ]);
        $csv = ! empty($f['csv']);
        $result = PlatformDb::read(function (ConnectionInterface $db) use ($f, $csv) {
            $q = $db->table('audit_logs')->leftJoin('users', 'users.id', '=', 'audit_logs.user_id')->leftJoin('organizations', 'organizations.id', '=', 'audit_logs.org_id');
            if (! empty($f['org_id'])) {
                $q->where('audit_logs.org_id', $f['org_id']);
            }
            if (! empty($f['user'])) {
                // A los superadministradores no se los puede buscar por nombre ni correo.
                $q->where('users.is_platform_admin', false)->where(fn ($w) => $w->where('users.name', 'ilike', '%'.$f['user'].'%')->orWhere('users.email', 'ilike', '%'.$f['user'].'%'));
            }
            if (! empty($f['action'])) {
                $q->where(fn ($w) => $w->where('audit_logs.action', 'ilike', '%'.$f['action'].'%')->orWhere('audit_logs.summary', 'ilike', '%'.$f['action'].'%'));
            }
            if (! empty($f['from'])) {
                $q->where('audit_logs.created_at', '>=', $f['from']);
            }
            if (! empty($f['to'])) {
                $q->where('audit_logs.created_at', '<', date('Y-m-d', strtotime($f['to'].' +1 day')));
            }
            $total = (clone $q)->count();
            $rows = $q->orderByDesc('audit_logs.id')->forPage($csv ? 1 : ($f['page'] ?? 1), $csv ? 5000 : 50)
                ->select(['audit_logs.id', 'audit_logs.created_at', 'organizations.name as organization', 'audit_logs.action', 'audit_logs.summary', 'audit_logs.before', 'audit_logs.after', 'audit_logs.ip'])
                ->selectRaw(User::nameSql().' as user')->get();

            return ['total' => $total, 'rows' => $rows, 'orgs' => $db->table('organizations')->orderBy('name')->get(['id', 'name'])];
        });
        $this->audit->record('platform.audit_view', $csv ? 'Descargó la bitácora global ('.count($result['rows']).' filas)' : 'Consultó la bitácora global', null, null, array_filter(array_diff_key($f, ['page' => 1, 'csv' => 1])) ?: null);

        if ($csv) {
            $out = "\u{FEFF}Fecha;Organización;Usuario;Acción;Resumen;IP\r\n";
            foreach ($result['rows'] as $r) {
                $out .= implode(';', array_map(fn ($v) => '"'.str_replace('"', '""', preg_match('/^[=+\-@]/', (string) $v) ? "'".$v : (string) $v).'"', [$r->created_at, $r->organization ?? 'Plataforma', $r->user ?? 'Sistema', $r->action, $r->summary, $r->ip]))."\r\n";
            }

            return response($out, 200, ['Content-Type' => 'text/csv; charset=UTF-8', 'Content-Disposition' => 'attachment; filename="bitacora-global-'.now()->format('Ymd-His').'.csv"']);
        }

        return response()->json(['data' => [
            'total' => $result['total'],
            'rows' => collect($result['rows'])->map(fn ($r) => ['id' => $r->id, 'at' => date(DATE_ATOM, strtotime($r->created_at)), 'organization' => $r->organization ?? 'Plataforma', 'user' => $r->user ?? 'Sistema', 'action' => $r->action, 'summary' => $r->summary, 'before' => $r->before ? json_decode($r->before, true) : null, 'after' => $r->after ? json_decode($r->after, true) : null, 'ip' => $r->ip])->values(),
            'orgs' => $result['orgs'],
        ]]);
    }

    private function validCidr(string $cidr): bool
    {
        [$ip, $bits] = array_pad(explode('/', $cidr, 2), 2, null);
        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return false;
        }
        if ($bits === null) {
            return true;
        }
        $max = str_contains($ip, ':') ? 128 : 32;

        return ctype_digit($bits) && (int) $bits >= ($max === 32 ? 16 : 48) && (int) $bits <= $max; // no se bloquean rangos enormes
    }
}

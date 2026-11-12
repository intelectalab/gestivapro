<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\User;
use App\Support\Audit\AuditChain;
use App\Support\Tenancy\OrgContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** Configuración · Auditoría: la bitácora de la organización, de la más nueva a la más antigua. */
class AuditLogController extends Controller
{
    /** S33b (UX-03): módulos para filtrar, por el prefijo de la acción. */
    public const MODULES = [
        'member' => 'Personas y accesos', 'role' => 'Roles', 'org' => 'Organización', 'settings' => 'Configuración', 'project' => 'Proyectos',
        'security' => 'Seguridad', 'finding' => 'Hallazgos', 'delivery' => 'Entregas', 'audit' => 'Auditorías', 'gantt' => 'Cronograma',
        'ai' => 'Inteligencia artificial', 'backup' => 'Copias', 'key' => 'Llaves', 'billing' => 'Plan y facturación', 'auth' => 'Ingreso',
    ];

    public function index(Request $request): JsonResponse
    {
        $page = $this->filtered($request)->orderByDesc('id')->paginate(25);

        $names = $this->names($page->pluck('user_id')->filter()->all());
        $platform = $this->platformIds($page->pluck('user_id')->filter()->all());

        return response()->json([
            'data' => $page->getCollection()->map(fn (AuditLog $l) => [
                'id' => $l->id,
                'at' => $l->created_at?->toIso8601String(),
                'user' => $names[$l->user_id] ?? 'Sistema',
                'action' => $l->action,
                'summary' => $l->summary,
                'before' => $l->before,
                'after' => $l->after,
                'ip' => isset($platform[$l->user_id]) ? null : $l->ip,
            ]),
            'meta' => ['page' => $page->currentPage(), 'pages' => $page->lastPage(), 'total' => $page->total()],
            'filters' => [
                'modules' => self::MODULES,
                'users' => User::whereIn('id', AuditLog::query()->whereNotNull('user_id')->select('user_id')->distinct())->where('is_platform_admin', false)->orderBy('name')->get(['id', 'name'])->map(fn (User $u) => ['id' => $u->id, 'name' => $u->name])->values(),
            ],
        ]);
    }

    /**
     * S33b (UX-03): exportación para auditorías externas (CSV, separador «;»), con la huella de cada registro para que se
     * pueda comprobar la cadena. Respeta los mismos filtros; hasta 20 000 filas.
     */
    public function export(Request $request): Response
    {
        $rows = $this->filtered($request)->orderBy('id')->limit(20000)->get();
        $names = $this->names($rows->pluck('user_id')->filter()->all());
        $platform = $this->platformIds($rows->pluck('user_id')->filter()->all());
        $csv = new \SplTempFileObject;
        $csv->fputcsv(['Fecha', 'Usuario', 'Acción', 'Resumen', 'Antes', 'Después', 'IP', 'Huella', 'Huella anterior'], ';');
        foreach ($rows as $l) {
            $csv->fputcsv(array_map(fn ($v) => $this->safe($v === null ? null : (string) $v), [$l->created_at?->toIso8601String(), $names[$l->user_id] ?? 'Sistema', $l->action, $l->summary, json_encode($l->before, JSON_UNESCAPED_UNICODE), json_encode($l->after, JSON_UNESCAPED_UNICODE), isset($platform[$l->user_id]) ? null : $l->ip, $l->hash, $l->prev_hash]), ';');
        }
        $csv->rewind();
        $body = "\u{FEFF}";
        while (! $csv->eof()) {
            $body .= $csv->fgets();
        }

        return response($body, 200, ['Content-Type' => 'text/csv; charset=UTF-8', 'Content-Disposition' => 'attachment; filename="bitacora.csv"']);
    }

    /**
     * Nombres de quienes actuaron. A la organización nunca se le muestra quién es el superadministrador.
     *
     * @param  list<int>  $ids
     * @return array<int, string>
     */
    private function names(array $ids): array
    {
        return User::whereIn('id', $ids)->get(['id', 'name', 'is_platform_admin'])->mapWithKeys(fn (User $u) => [$u->id => $u->is_platform_admin ? 'Superadministrador' : $u->name])->all();
    }

    /**
     * @param  list<int>  $ids
     * @return array<int, true>
     */
    private function platformIds(array $ids): array
    {
        return array_fill_keys(User::whereIn('id', $ids)->where('is_platform_admin', true)->pluck('id')->all(), true);
    }

    /** Lo que empieza con = + - @ se antepone con «'» para que la planilla no lo ejecute como fórmula. */
    private function safe(?string $v): string
    {
        $v = (string) $v;

        return preg_match('/^[=+\-@\t\r]/', $v) ? "'".$v : $v;
    }

    /** @return Builder<AuditLog> */
    private function filtered(Request $request): Builder
    {
        $data = $request->validate([
            'q' => ['nullable', 'string', 'max:200'],
            'usuario' => ['nullable', 'integer'],
            'modulo' => ['nullable', 'string', 'in:'.implode(',', array_keys(self::MODULES))],
            'desde' => ['nullable', 'date_format:Y-m-d'],
            'hasta' => ['nullable', 'date_format:Y-m-d'],
        ]);
        $q = trim((string) ($data['q'] ?? ''));

        return AuditLog::query()
            ->when($q !== '', fn ($w) => $w->where(fn ($x) => $x->where('summary', 'ilike', '%'.addcslashes($q, '%_\\').'%')->orWhere('action', 'ilike', '%'.addcslashes($q, '%_\\').'%')))
            ->when($data['usuario'] ?? null, fn ($w, $u) => $w->where('user_id', $u))
            ->when($data['modulo'] ?? null, fn ($w, $m) => $w->where('action', 'like', addcslashes($m, '%_\\').'%'))
            ->when($data['desde'] ?? null, fn ($w, $d) => $w->where('created_at', '>=', $d.' 00:00:00'))
            ->when($data['hasta'] ?? null, fn ($w, $d) => $w->where('created_at', '<=', $d.' 23:59:59'));
    }

    /** S26 (TEC-10): «Verificar ahora» revisa la cadena de huellas de la organización. */
    public function verify(OrgContext $context, AuditChain $chain): JsonResponse
    {
        $result = $chain->verify(AuditChain::keyFor($context->orgId()));

        return response()->json([
            'data' => $result,
            'message' => $result['ok'] ? "La bitácora está intacta: {$result['rows']} registros encadenados revisados." : "La bitácora fue alterada en el registro #{$result['broken_at']}: {$result['reason']}.",
        ], $result['ok'] ? 200 : 409);
    }
}

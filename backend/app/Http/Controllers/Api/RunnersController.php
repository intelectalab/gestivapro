<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ScanJob;
use App\Models\ScanRunner;
use App\Models\VulnIntel;
use App\Support\Audit\AuditLogger;
use App\Support\Auth\Access;
use App\Support\Security\IntelSync;
use App\Support\Security\ParseException;
use App\Support\Tenancy\OrgContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Runners e integraciones externas (S4):
 *  - Plataforma › Runners (superadministrador): runners que atienden a todas las organizaciones.
 *  - Configuración › Integraciones externas (Administrador): estado de EPSS, KEV, OSV y la base de Trivy,
 *    y los runners propios de la organización. El modo sin internet y la carga manual de bases son de
 *    toda la instalación: solo el superadministrador los cambia.
 * El token de un runner se muestra una sola vez; se guarda solo su hash.
 */
class RunnersController extends Controller
{
    public function __construct(private readonly OrgContext $context, private readonly Access $access, private readonly AuditLogger $audit) {}

    // ---------- Plataforma ----------

    public function platformIndex(): JsonResponse
    {
        $runners = $this->context->runAsSystem(fn () => ScanRunner::with('organization:id,name')->orderBy('status')->orderBy('name')->get());

        return response()->json(['data' => ['runners' => $runners->map(fn (ScanRunner $r) => $this->row($r))->values()]]);
    }

    public function platformStore(Request $request): JsonResponse
    {
        return $this->create($request, null);
    }

    public function platformRevoke(int $runner): JsonResponse
    {
        $model = $this->context->runAsSystem(fn () => ScanRunner::findOrFail($runner));

        return $this->revoke($model);
    }

    // ---------- Organización ----------

    public function orgIndex(Request $request): JsonResponse
    {
        $orgId = $this->context->orgId();
        $runners = $this->context->runAsSystem(fn () => ScanRunner::where('org_id', $orgId)->orderBy('status')->orderBy('name')->get());
        $platform = $this->context->runAsSystem(fn () => ScanRunner::whereNull('org_id')->where('status', 'activo')->count());

        return response()->json(['data' => [
            'intel' => $this->intelView(),
            'runners' => $runners->map(fn (ScanRunner $r) => $this->row($r))->values(),
            'platform_runners' => $platform,
            'can' => ['runners' => $this->access->isOrgAdmin($request->user()), 'platform' => (bool) $request->user()->is_platform_admin],
        ]]);
    }

    public function orgStore(Request $request): JsonResponse
    {
        if (! $this->access->isOrgAdmin($request->user())) {
            return response()->json(['message' => 'Solo el Administrador de la organización registra runners propios.'], 403);
        }

        return $this->create($request, $this->context->orgId());
    }

    public function orgRevoke(Request $request, int $runner): JsonResponse
    {
        if (! $this->access->isOrgAdmin($request->user())) {
            return response()->json(['message' => 'Solo el Administrador de la organización revoca runners propios.'], 403);
        }
        $orgId = $this->context->orgId();
        $model = $this->context->runAsSystem(fn () => ScanRunner::where('org_id', $orgId)->find($runner));
        if (! $model) {
            return response()->json(['message' => 'No encontramos ese runner.'], 404);
        }

        return $this->revoke($model);
    }

    // ---------- Integraciones (toda la instalación) ----------

    public function updateIntel(Request $request): JsonResponse
    {
        $data = $request->validate(['offline' => ['sometimes', 'boolean'], 'enabled' => ['sometimes', 'array'], 'enabled.*' => ['boolean']]);
        $enabled = array_intersect_key($data['enabled'] ?? [], array_flip(IntelSync::SOURCES));
        IntelSync::saveState(array_filter(['offline' => $data['offline'] ?? null, 'enabled' => $enabled ?: null], fn ($v) => $v !== null), $request->user()->id);
        $this->audit->record('platform.intel', 'Cambió las integraciones externas', null, null, $data);

        return response()->json(['message' => 'Integraciones guardadas.']);
    }

    public function uploadIntel(Request $request, string $source, IntelSync $intel): JsonResponse
    {
        $request->validate(['file' => ['required', 'file', 'max:51200']], ['file.max' => 'El archivo puede pesar hasta 50 MB.']);
        try {
            $count = $intel->import($source, (string) file_get_contents($request->file('file')->getRealPath()));
        } catch (ParseException $e) {
            return response()->json(['message' => $e->getMessage(), 'errors' => ['file' => [$e->getMessage()]]], 422);
        }
        $this->audit->record('platform.intel_upload', 'Cargó a mano la base '.strtoupper($source)." ({$count} CVE)");

        return response()->json(['message' => strtoupper($source)." cargada: {$count} CVE. Las prioridades se recalcularon."]);
    }

    public function syncIntel(IntelSync $intel): JsonResponse
    {
        $result = $intel->sync();

        return response()->json(['message' => 'EPSS: '.$result['epss'].' · KEV: '.$result['kev'].'.']);
    }

    // ---------- Ayudantes ----------

    private function create(Request $request, ?string $orgId): JsonResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'min:2', 'max:80', 'regex:/^[A-Za-z0-9._-]+$/'], 'kind' => ['required', Rule::in(ScanRunner::KINDS)]], ['name.regex' => 'El nombre lleva letras, números, puntos y guiones (por ejemplo runner-codigo-1).']);
        $plain = 'tfr_'.Str::random(40);
        $runner = $this->context->runAsSystem(fn () => ScanRunner::create(['org_id' => $orgId, 'name' => $data['name'], 'kind' => $data['kind'], 'prefix' => substr($plain, 0, 8), 'token_hash' => hash('sha256', $plain), 'status' => 'activo', 'created_by' => $request->user()->id]));
        $this->audit->record('runner.create', "Registró el runner {$runner->name} ({$runner->prefix}…, ".($orgId ? 'de la organización' : 'de la plataforma').')', $runner);

        return response()->json(['data' => ['token' => $plain, 'kind' => $runner->kind], 'message' => 'Runner registrado. Copia el token ahora: no se vuelve a mostrar.'], 201);
    }

    private function revoke(ScanRunner $runner): JsonResponse
    {
        $this->context->runAsSystem(function () use ($runner): void {
            $runner->forceFill(['status' => 'revocado'])->save();
            // Lo que tenía tomado vuelve a la cola para otro runner.
            ScanJob::where('runner_id', $runner->id)->where('status', 'corriendo')->get()->each(function (ScanJob $j): void {
                $j->appendLog('El runner fue revocado: el trabajo vuelve a la cola.');
                $j->forceFill(['status' => 'en_cola', 'runner_id' => null, 'started_at' => null])->save();
            });
        });
        $this->audit->record('runner.revoke', "Revocó el runner {$runner->name} ({$runner->prefix}…)", $runner);

        return response()->json(['message' => 'Runner revocado: su token ya no sirve.']);
    }

    /** @return array<string, mixed> */
    private function row(ScanRunner $r): array
    {
        $jobsToday = $this->context->runAsSystem(fn () => ScanJob::where('runner_id', $r->id)->where('started_at', '>=', today())->count());

        return [
            'id' => $r->id,
            'name' => $r->name,
            'kind' => $r->kind,
            'engines' => ScanRunner::ENGINES[$r->kind] ?? [],
            'prefix' => $r->prefix,
            'scope' => $r->organization?->name,
            'status' => $r->status,
            'online' => $r->isActive() && $r->last_seen_at?->gt(now()->subMinutes(2)),
            'version' => $r->version,
            'last_seen_at' => $r->last_seen_at?->toIso8601String(),
            'last_ip' => $r->last_ip,
            'jobs_today' => $jobsToday,
        ];
    }

    /** @return array<string, mixed> */
    private function intelView(): array
    {
        $state = IntelSync::state();

        return $state + ['counts' => [
            'epss' => VulnIntel::whereNotNull('epss')->count(),
            'kev' => VulnIntel::where('kev', true)->count(),
        ]];
    }
}

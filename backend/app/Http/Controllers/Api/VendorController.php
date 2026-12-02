<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AiProvider;
use App\Models\Audit;
use App\Models\Project;
use App\Models\User;
use App\Models\Vendor;
use App\Support\Ai\Assistant;
use App\Support\Ai\Providers;
use App\Support\Audit\AuditLogger;
use App\Support\Auth\Access;
use App\Support\Organizations\OrgSettings;
use App\Support\Projects\ProjectAccess;
use App\Support\Tenancy\OrgContext;
use App\Support\Vendors\VendorStats;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Validation\Rule;

/**
 * S12 · Proveedores (quién desarrolla el software, comparado por sus auditorías) y la configuración
 * del asistente con IA de la organización.
 * Ven proveedores: el Administrador y el Área de revisión (todos) y quien audita o revisa (los de sus proyectos).
 */
class VendorController extends Controller
{
    public function __construct(private readonly ProjectAccess $projects, private readonly Access $access, private readonly VendorStats $stats) {}

    public function index(Request $request): JsonResponse
    {
        $ids = $this->visibleProjectIds($request->user());
        if ($ids === []) {
            return response()->json(['message' => 'No tienes acceso a proveedores.'], 403);
        }
        $vendorIds = Audit::whereIn('project_id', $ids)->whereNotNull('vendor_id')->distinct()->pluck('vendor_id');
        $rows = Vendor::whereIn('id', $vendorIds->all() ?: [0])->orderBy('name')->get()
            ->map(fn (Vendor $v) => collect($this->stats->for($v, $ids))->except('history')->all())->values();

        return response()->json(['data' => ['vendors' => $rows, 'can_edit' => $this->access->can($request->user(), 'settings_manage')]]);
    }

    public function show(Request $request, Vendor $vendor): JsonResponse
    {
        $ids = $this->visibleProjectIds($request->user());
        if ($ids === [] || ! Audit::where('vendor_id', $vendor->id)->whereIn('project_id', $ids)->exists()) {
            return response()->json(['message' => 'No encontramos ese proveedor.'], 404);
        }

        return response()->json(['data' => $this->stats->for($vendor, $ids) + $vendor->only(['ruc', 'contact', 'notes'])]);
    }

    public function update(Request $request, Vendor $vendor, AuditLogger $log): JsonResponse
    {
        $data = $request->validate(['ruc' => ['nullable', 'digits:11'], 'contact' => ['nullable', 'string', 'max:200'], 'notes' => ['nullable', 'string', 'max:2000']], ['ruc.digits' => 'El RUC tiene 11 dígitos.']);
        $vendor->update($data);
        $log->record('vendor.update', "Cambió los datos del proveedor {$vendor->name}", $vendor);

        return response()->json(['message' => 'Proveedor guardado.']);
    }

    /** @return list<int> */
    private function visibleProjectIds(User $user): array
    {
        $all = $this->access->isOrgAdmin($user) || in_array('projects_all', $this->access->orgPermissions($user), true);

        return $this->projects->visibleQuery($user)->get()
            ->filter(fn (Project $p) => $all || $this->projects->can($user, $p, 'audit_perform') || $this->projects->can($user, $p, 'audit_issue'))
            ->pluck('id')->all();
    }

    // ───────────────────────── Asistente con IA (Configuración) ─────────────────────────

    public function assistant(OrgSettings $settings): JsonResponse
    {
        $cfg = AiProvider::firstOrNew(['usage' => 'asistente'], ['daily_limit' => 200]);

        return response()->json(['data' => [
            'enabled' => (bool) $cfg->enabled, 'provider' => $cfg->provider, 'model' => $cfg->model, 'base_url' => $cfg->base_url, 'daily_limit' => (int) $cfg->daily_limit,
            'has_key' => (bool) $cfg->api_key_encrypted,
            'providers' => Providers::labels(), 'default_models' => Assistant::DEFAULT_MODELS, 'catalog' => Providers::forScreens(),
        ]]);
    }

    public function updateAssistant(Request $request, OrgSettings $settings): JsonResponse
    {
        $data = $request->validate([
            'enabled' => ['required', 'boolean'],
            'provider' => ['nullable', Rule::in(Providers::keys())],
            'model' => ['nullable', 'string', 'max:100', 'regex:/^[A-Za-z0-9._:\/-]+$/'],
            'base_url' => ['nullable', 'url:https', 'max:255'],
            'api_key' => ['nullable', 'string', 'min:10', 'max:500'],
            'daily_limit' => ['required', 'integer', 'min:1', 'max:5000'],
            'price_in' => ['nullable', 'numeric', 'min:0', 'max:1000'],
            'price_out' => ['nullable', 'numeric', 'min:0', 'max:1000'],
        ], ['base_url.url' => 'La dirección debe empezar con https://', 'model.regex' => 'El modelo solo lleva letras, números, punto, guion, dos puntos y barra.']);
        $current = AiProvider::firstOrNew(['usage' => 'asistente']);
        $key = ! empty($data['api_key']) ? Crypt::encryptString($data['api_key']) : $current->api_key_encrypted;
        if ($data['enabled'] && (empty($data['provider']) || empty($data['model']) || ! $key)) {
            return response()->json(['message' => 'Para activar el asistente elige el proveedor, el modelo y pega la clave de API.', 'errors' => ['provider' => ['Completa proveedor, modelo y clave.']]], 422);
        }
        if (($data['provider'] ?? null) === 'compatible' && $data['enabled'] && empty($data['base_url'])) {
            return response()->json(['message' => 'Un proveedor compatible necesita su dirección https://', 'errors' => ['base_url' => ['Escribe la dirección.']]], 422);
        }
        $before = $current->exists ? $current->only(['enabled', 'provider', 'model', 'base_url', 'daily_limit']) : null;
        $current->fill([
            'enabled' => (bool) $data['enabled'], 'provider' => $data['provider'] ?? null, 'model' => $data['model'] ?? null,
            'base_url' => ($data['provider'] ?? null) === 'compatible' ? ($data['base_url'] ?? null) : null,
            'api_key_encrypted' => $key, 'daily_limit' => (int) $data['daily_limit'],
        ] + AiSettingsController::prices($data));
        $current->org_id = $this->orgId();
        $current->save();
        app(AuditLogger::class)->record('settings.ai', $data['enabled'] ? 'Activó o cambió el asistente con IA' : 'Apagó el asistente con IA', null, $before, $current->only(['enabled', 'provider', 'model', 'base_url', 'daily_limit']));
        $settings->put('modules', ['ai' => (bool) $data['enabled']], 'Módulo de asistente con IA');

        return response()->json(['message' => $data['enabled'] ? 'Asistente activado. La clave quedó cifrada y no se vuelve a mostrar.' : 'Asistente apagado.']);
    }

    private function orgId(): string
    {
        return (string) app(OrgContext::class)->orgId();
    }
}

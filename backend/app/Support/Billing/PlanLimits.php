<?php

namespace App\Support\Billing;

use App\Models\Membership;
use App\Models\Organization;
use App\Models\Plan;
use App\Models\Project;
use App\Models\ProjectFile;
use App\Models\ScanJob;
use App\Models\SecAsset;
use App\Support\Tenancy\OrgContext;
use Illuminate\Support\Facades\DB;

/**
 * Límites y módulos del plan de cada organización (S14-3).
 *
 * Al 100 % solo se bloquea crear lo nuevo (invitar, crear proyecto, agregar activo, escanear, subir
 * archivos); lo que ya existe sigue funcionando. La interna y las dedicadas no tienen límites.
 * La prueba gratuita usa los límites y módulos de su propio plan «Prueba» (los de Profesional).
 */
class PlanLimits
{
    /** @var array<string, Plan> planes ya leídos en este pedido */
    private array $plans = [];

    public function __construct(private readonly OrgContext $context) {}

    public function planFor(Organization $org): Plan
    {
        $key = $org->isBilled() ? ($org->plan_key ?: 'prueba') : 'interno';

        return $this->plans[$key] ??= Plan::find($key) ?? new Plan(['key' => $key, 'name' => $key, 'limits' => [], 'features' => array_fill_keys(array_keys(Plan::FEATURES), true)]);
    }

    public function current(): ?Organization
    {
        $id = $this->context->orgId();

        return $id ? $this->context->runAsSystem(fn () => Organization::find($id)) : null;
    }

    /** ¿El plan de la organización incluye este módulo? (audits, portal, coverage, cloud) */
    public function allows(string $feature, ?Organization $org = null): bool
    {
        $org ??= $this->current();

        return ! $org || $this->planFor($org)->includes($feature);
    }

    /**
     * Uso actual de cada recurso del plan.
     *
     * @return array<string, int|float>
     */
    public function usage(Organization $org): array
    {
        return $this->context->runForOrg($org->id, function (): array {
            $start = now()->startOfMonth();
            $seconds = (int) ScanJob::whereNotNull('started_at')->where('started_at', '>=', $start)
                ->sum(DB::raw('EXTRACT(EPOCH FROM (COALESCE(finished_at, NOW()) - started_at))'));
            $bytes = (int) ProjectFile::withTrashed()->sum('bytes') + (int) SecAsset::sum('file_bytes');

            return [
                'users' => Membership::withoutPlatformAdmins()->where('status', 'activa')->count(),
                'projects' => Project::count(),
                'assets' => SecAsset::where('active', true)->count(),
                'scan_minutes' => (int) ceil($seconds / 60),
                'storage_gb' => round($bytes / 1024 ** 3, 2),
            ];
        });
    }

    /**
     * Uso, límite y porcentaje de cada recurso, para la pantalla «Plan, pagos y cuenta».
     *
     * @return list<array{key: string, label: string, used: int|float, limit: int|null, percent: int|null}>
     */
    public function summary(Organization $org): array
    {
        $plan = $this->planFor($org);
        $usage = $this->usage($org);
        $rows = [];
        foreach (Plan::LIMITS as $key => $label) {
            $limit = $plan->limit($key);
            $rows[] = ['key' => $key, 'label' => $label, 'used' => $usage[$key], 'limit' => $limit, 'percent' => $limit ? (int) min(999, floor($usage[$key] * 100 / max(1, $limit))) : null];
        }

        return $rows;
    }

    /**
     * Antes de crear algo nuevo: corta con un mensaje claro si el plan ya llegó al límite.
     *
     * @param  int|float  $adding  cuánto se agrega (archivos: GB)
     */
    public function assertCanAdd(string $resource, int|float $adding = 1, ?Organization $org = null): void
    {
        $message = $this->limitMessage($resource, $adding, $org);
        if ($message !== null) {
            abort(response()->json(['message' => $message, 'code' => 'plan_limit'], 402));
        }
    }

    /** Mensaje para quien intenta pasar el límite, o nulo si todavía cabe (sirve también fuera de un pedido web). */
    public function limitMessage(string $resource, int|float $adding = 1, ?Organization $org = null): ?string
    {
        $org ??= $this->current();
        if (! $org || ! $org->isBilled()) {
            return null;
        }
        if ($org->isReadOnly()) {
            return 'La cuenta está en solo lectura: no se puede crear nada nuevo hasta regularizar el pago en «Plan y pagos».';
        }
        $limit = $this->planFor($org)->limit($resource);
        if ($limit === null) {
            return null;
        }
        $used = $this->usage($org)[$resource];
        // Los minutos de escaneo se saben al terminar: se corta cuando ya se usaron todos los del mes.
        if (! ($resource === 'scan_minutes' ? $used >= $limit : $used + $adding > $limit)) {
            return null;
        }
        $what = match ($resource) {
            'users' => "usuarios ({$limit})",
            'projects' => "proyectos ({$limit})",
            'assets' => "activos ({$limit})",
            'scan_minutes' => "minutos de escaneo de este mes ({$limit})",
            default => "almacenamiento ({$limit} GB)",
        };

        return "Tu plan {$this->planFor($org)->name} llegó al límite de {$what}. Lo que ya existe sigue funcionando; para agregar más, cambia de plan en «Plan y pagos».";
    }

    /** Corta con un mensaje claro si el plan no incluye el módulo. */
    public function assertAllows(string $feature, ?Organization $org = null): void
    {
        $message = $this->featureMessage($feature, $org);
        if ($message !== null) {
            abort(response()->json(['message' => $message, 'code' => 'plan_feature'], 402));
        }
    }

    public function featureMessage(string $feature, ?Organization $org = null): ?string
    {
        $org ??= $this->current();
        if (! $org || $this->allows($feature, $org)) {
            return null;
        }
        $needs = in_array($feature, ['coverage', 'cloud'], true) ? 'Empresa' : 'Profesional o Empresa';

        return Plan::FEATURES[$feature]." no está incluido en tu plan {$this->planFor($org)->name}. Está en el plan {$needs}.";
    }
}

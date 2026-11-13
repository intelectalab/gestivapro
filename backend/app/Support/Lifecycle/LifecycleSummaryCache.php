<?php

namespace App\Support\Lifecycle;

use App\Models\CiRun;
use App\Models\LifecycleGate;
use App\Models\LifecyclePhase;
use App\Models\Organization;
use App\Models\OrgSetting;
use App\Models\Project;
use App\Models\Repository;
use App\Models\Threat;
use App\Models\ThreatModel;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * S36 · D-36-4: la vista general del Ciclo de vida recalculaba las puertas (y el Estándar mínimo) de cada
 * proyecto en cada visita (1,7–2,6 s con 6 proyectos en producción). Ahora guarda el resumen de cada proyecto
 * 5 minutos y lo borra apenas cambia algo del proyecto: cualquier registro con `project_id` (hallazgos,
 * versiones, incidencias, escaneos, despliegues, evidencias…), sus puertas y fases, el CI de su repositorio,
 * el modelo de amenazas y los ajustes de la organización. Los 5 minutos cubren lo que cambia solo con el
 * tiempo (por ejemplo, un escaneo web que deja de ser de los últimos 30 días).
 *
 * Solo lo usa la vista general: la pantalla del ciclo de cada proyecto y el avance de fase calculan siempre
 * en el momento.
 *
 * OJO: lo guardado es igual para todos los que ven el proyecto. No agregar al resumen textos que dependan de
 * quién mira (por ejemplo nombres de personas: `User::name` muestra «Superadministrador» salvo a él mismo, S23).
 */
class LifecycleSummaryCache
{
    public const TTL_SECONDS = 300;

    /**
     * @param  Closure(): array<string, mixed>  $compute
     * @return array<string, mixed>
     */
    public static function remember(Project $project, Closure $compute): array
    {
        return Cache::remember(self::key($project->id, (string) $project->org_id), self::TTL_SECONDS, $compute);
    }

    /** Se llama en cada guardado o borrado de Eloquent; resuelve a qué proyecto u organización toca. */
    public static function touched(Model $model): void
    {
        try {
            self::forget($model);
        } catch (Throwable $e) {
            report($e); // si la caché falla, el cambio ya se guardó: a lo sumo el resumen queda viejo 5 minutos
        }
    }

    private static function forget(Model $model): void
    {
        $projectId = match (true) {
            $model instanceof Project => $model->id,
            $model instanceof LifecyclePhase => $model->project_id,
            $model instanceof LifecycleGate => LifecyclePhase::whereKey($model->phase_id)->value('project_id'),
            $model instanceof Threat => ThreatModel::whereKey($model->model_id)->value('project_id'),
            $model instanceof CiRun => Repository::whereKey($model->repository_id)->value('project_id'),
            default => $model->getAttribute('project_id'),
        };
        if ($projectId) {
            $orgId = $model->getAttribute('org_id');
            self::forgetProject((int) $projectId, $orgId !== null ? (string) $orgId : null);

            return;
        }
        if ($model instanceof OrgSetting || $model instanceof Organization) {
            self::bumpOrganization((string) ($model instanceof Organization ? $model->id : $model->org_id));
        }
    }

    public static function forgetProject(int $projectId, ?string $orgId = null): void
    {
        $orgId ??= (string) Project::whereKey($projectId)->value('org_id');
        Cache::forget(self::key($projectId, $orgId));
    }

    /** Un cambio en los ajustes de la organización vale para todos sus proyectos: cambia la generación de sus llaves. */
    public static function bumpOrganization(string $orgId): void
    {
        Cache::forever(self::orgKey($orgId), (int) Cache::get(self::orgKey($orgId), 0) + 1);
    }

    private static function key(int $projectId, string $orgId): string
    {
        return "lifecycle:summary:{$projectId}:".(int) Cache::get(self::orgKey($orgId), 0);
    }

    private static function orgKey(string $orgId): string
    {
        return "lifecycle:org:{$orgId}";
    }
}

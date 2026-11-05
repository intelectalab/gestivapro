<?php

namespace App\Support\Lifecycle;

use App\Models\CiRun;
use App\Models\Deployment;
use App\Models\Environment;
use App\Models\Issue;
use App\Models\LifecycleGate;
use App\Models\LifecyclePhase;
use App\Models\Project;
use App\Models\Repository;
use App\Models\ThreatModel;
use App\Models\User;
use App\Models\Version;
use App\Support\Delivery\Standard;
use App\Support\Integrations\Webhooks;
use App\Support\Organizations\OrgSettings;
use App\Support\Projects\Activities;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Ciclo de vida del proyecto: fases en orden (solo una «en curso») y puertas de calidad.
 * Una fase avanza cuando todas sus puertas cumplen; si el proyecto tiene «Bloquear el avance si una
 * puerta falla» apagado, puede avanzar igual y queda anotado. Las puertas de seguridad (S5) salen
 * del Estándar mínimo: «Sin hallazgos críticos abiertos» mira los hallazgos que bloquean y
 * «Estándar mínimo completo» el semáforo de la versión; una entrega forzada las deja pasar.
 * El modelo de amenazas (S13) bloquea solo si la organización lo exige.
 */
class Lifecycle
{
    /** @var array<int, array<string, mixed>> evaluación del Estándar por proyecto, dentro de una misma evaluación del ciclo */
    private array $standardCache = [];

    /** @var array<string, array{state: string, detail: string}> comprobaciones ya hechas (CI, despliegues, versión) dentro de una misma evaluación */
    private array $checkCache = [];

    /** @var array<int, Version|false> versión «En curso» de cada proyecto (false: no tiene), la comparten la puerta de versión y el Estándar */
    private array $versionCache = [];

    /** @var array<string, bool> si cada organización exige el modelo de amenazas (se lee una vez) */
    private array $requireThreatModel = [];

    /** Copia las fases y puertas del modelo elegido (reemplaza las que hubiera). */
    public function initialize(Project $project, ?string $model = null): void
    {
        $model ??= $project->lifecycle;
        DB::transaction(function () use ($project, $model): void {
            LifecyclePhase::where('project_id', $project->id)->delete();
            foreach (config("lifecycle.phases.$model", []) as $i => $phase) {
                $p = $this->newPhase($project, $phase['name'], $i, $i === 0 ? 'en_curso' : 'pendiente');
                foreach ($phase['gates'] as $j => $gate) {
                    $this->newGate($p, $gate['kind'], $gate['check'] ?? null, $gate['name'] ?? null, $j);
                }
            }
            if ($project->lifecycle !== $model) {
                $project->forceFill(['lifecycle' => $model])->save();
            }
        });
    }

    /**
     * Estado del ciclo con cada puerta evaluada.
     *
     * @return array<string, mixed>
     */
    public function evaluate(Project $project): array
    {
        $phases = LifecyclePhase::with(['gates' => fn ($q) => $q->orderBy('position'), 'gates.approver:id,name', 'approver:id,name'])->where('project_id', $project->id)->orderBy('position')->get();
        $this->standardCache = [];
        $this->checkCache = [];
        $context = $this->context($project);
        $current = $phases->firstWhere('status', 'en_curso');

        $rows = $phases->map(function (LifecyclePhase $phase) use ($context) {
            // En una fase ya aprobada las puertas no se vuelven a revisar: cuenta lo que pasó al aprobarla.
            $closed = $phase->status === 'aprobada'
                ? ['state' => 'aprobada', 'detail' => 'Fase aprobada el '.$phase->approved_at?->format('d/m').($phase->forced ? ' con puertas pendientes' : '')]
                : null;
            $gates = $phase->gates->map(fn (LifecycleGate $g) => ['id' => $g->id, 'kind' => $g->kind, 'check_key' => $g->check_key, 'name' => $g->name] + ($closed && $g->kind !== 'security' ? $closed : $this->gate($g, $context)))->values();

            return [
                'id' => $phase->id,
                'name' => $phase->name,
                'status' => $phase->status,
                'started_at' => $phase->started_at?->toIso8601String(),
                'approved_at' => $phase->approved_at?->toIso8601String(),
                'approved_by' => $phase->approver?->name,
                'forced' => $phase->forced,
                'gates' => $gates,
                'blocking' => $gates->filter(fn ($g) => in_array($g['state'], ['falla', 'pendiente'], true))->values(),
            ];
        })->values();

        $counted = $rows->flatMap(fn ($p) => collect($p['gates'])->where('kind', '!=', 'security')->map(fn ($g) => $p['status'] === 'aprobada' || $g['state'] === 'cumple'));
        $currentRow = $current ? $rows->firstWhere('id', $current->id) : null;

        return [
            'model' => $project->lifecycle,
            'model_name' => config("lifecycle.models.{$project->lifecycle}", $project->lifecycle),
            'block' => $project->lifecycle_block,
            'phases' => $rows,
            'current' => $currentRow ? ['id' => $currentRow['id'], 'name' => $currentRow['name']] : null,
            'gates_passed' => $counted->filter()->count(),
            'gates_total' => $counted->count(),
            'blocked_by' => $currentRow && $currentRow['blocking']->isNotEmpty() ? $currentRow['blocking']->first()['name'].': '.$currentRow['blocking']->first()['detail'] : null,
        ];
    }

    /** Aprueba la fase en curso y pasa a la siguiente. */
    public function advance(Project $project, User $actor): LifecyclePhase
    {
        $state = $this->evaluate($project);
        $current = $state['current'] ? LifecyclePhase::find($state['current']['id']) : null;
        if (! $current) {
            $this->fail('No hay una fase en curso.');
        }
        $next = LifecyclePhase::where('project_id', $project->id)->where('position', '>', $current->position)->orderBy('position')->first();
        if (! $next) {
            $this->fail("«{$current->name}» es la última fase: el proyecto ya está en operación.");
        }
        $blocking = collect($state['phases'])->firstWhere('id', $current->id)['blocking'];
        if ($blocking->isNotEmpty() && $project->lifecycle_block) {
            $this->fail('No se puede avanzar: '.$blocking->map(fn ($g) => "«{$g['name']}» ({$g['detail']})")->implode('; ').'.');
        }

        DB::transaction(function () use ($current, $next, $actor, $blocking): void {
            $current->forceFill(['status' => 'aprobada', 'approved_by' => $actor->id, 'approved_at' => now(), 'forced' => $blocking->isNotEmpty()])->save();
            $next->forceFill(['status' => 'en_curso', 'started_at' => now()])->save();
        });

        $note = $blocking->isNotEmpty() ? ' con puertas pendientes (el bloqueo está apagado)' : '';
        Activities::log($project, null, 'lifecycle.advance', "Fase «{$current->name}» aprobada{$note}; empieza «{$next->name}»", ['from' => $current->name, 'to' => $next->name, 'pending' => $blocking->pluck('name')->all()]);
        Webhooks::dispatch($project, 'lifecycle.phase', "Fase «{$current->name}» aprobada; empieza «{$next->name}»", ['from' => $current->name, 'to' => $next->name]);

        return $next;
    }

    public function approveGate(Project $project, LifecycleGate $gate, User $actor, bool $approve): void
    {
        if ($gate->kind !== 'manual') {
            $this->fail('Solo se aprueban a mano las puertas manuales; las automáticas las revisa el sistema.');
        }
        if ($gate->phase->status === 'aprobada') {
            $this->fail('Esa fase ya se aprobó.');
        }
        $gate->forceFill($approve ? ['approved_by' => $actor->id, 'approved_at' => now()] : ['approved_by' => null, 'approved_at' => null])->save();
        Activities::log($project, null, $approve ? 'lifecycle.gate_approve' : 'lifecycle.gate_revoke', ($approve ? 'Aprobó' : 'Quitó la aprobación de')." la puerta «{$gate->name}» de «{$gate->phase->name}»");
    }

    /**
     * Orquestación: cambia nombres, orden y puertas de las fases. Las fases que no vienen se quitan
     * (si era la fase en curso, pasa a en curso la primera que no esté aprobada).
     *
     * @param  list<array{id?: int|null, name: string, gates?: list<array{id?: int|null, kind: string, check_key?: string|null, name?: string|null}>}>  $phases
     */
    public function configure(Project $project, array $phases): void
    {
        DB::transaction(function () use ($project, $phases): void {
            $existing = LifecyclePhase::with('gates')->where('project_id', $project->id)->get()->keyBy('id');
            $kept = [];

            foreach (array_values($phases) as $i => $p) {
                $phase = isset($p['id']) ? $existing->get((int) $p['id']) : null;
                if (isset($p['id']) && ! $phase) {
                    $this->fail('Una de las fases no es de este proyecto.');
                }
                if ($phase) {
                    $phase->forceFill(['name' => trim($p['name']), 'position' => $i])->save();
                } else {
                    $phase = $this->newPhase($project, trim($p['name']), $i, 'pendiente');
                }
                $kept[] = $phase->id;

                $gateIds = [];
                foreach (array_values($p['gates'] ?? []) as $j => $g) {
                    $gate = isset($g['id']) ? $phase->gates->firstWhere('id', (int) $g['id']) : null;
                    if ($gate) {
                        $gate->forceFill(['position' => $j] + ($gate->kind === 'manual' ? ['name' => trim((string) ($g['name'] ?? $gate->name))] : []))->save();
                    } else {
                        $gate = $this->newGate($phase, $g['kind'], $g['check_key'] ?? null, $g['name'] ?? null, $j);
                    }
                    $gateIds[] = $gate->id;
                }
                LifecycleGate::where('phase_id', $phase->id)->whereNotIn('id', $gateIds)->delete();
            }

            LifecyclePhase::where('project_id', $project->id)->whereNotIn('id', $kept)->delete();
            if (! LifecyclePhase::where('project_id', $project->id)->where('status', 'en_curso')->exists()) {
                LifecyclePhase::where('project_id', $project->id)->where('status', 'pendiente')->orderBy('position')->first()?->forceFill(['status' => 'en_curso', 'started_at' => now()])->save();
            }
        });
        Activities::log($project, null, 'lifecycle.configure', 'Cambió las fases y puertas del ciclo de vida');
    }

    /** @return array{state: string, detail: string} */
    private function gate(LifecycleGate $gate, array $ctx): array
    {
        if ($gate->kind === 'manual') {
            return $gate->approved_at
                ? ['state' => 'cumple', 'detail' => 'Aprobada por '.($gate->approver?->name ?? 'alguien').' el '.$gate->approved_at->format('d/m')]
                : ['state' => 'pendiente', 'detail' => 'Falta que alguien con «Aprobar» la apruebe'];
        }
        if ($gate->kind === 'security') {
            return $this->securityGate($gate->check_key, $ctx);
        }

        // La misma comprobación en varias fases del proyecto se calcula una sola vez.
        return $this->checkCache[$gate->check_key ?? ''] ??= match ($gate->check_key) {
            'ci_green' => $this->ciGreen($ctx),
            'staging_ok' => $this->deployedOk($ctx, 'staging', 'Staging'),
            'production_ok' => $this->deployedOk($ctx, 'produccion', 'Producción'),
            'version_done' => $this->versionDone($ctx),
            default => ['state' => 'falla', 'detail' => 'Comprobación desconocida'],
        };
    }

    /** @return array{state: string, detail: string} */
    private function securityGate(?string $check, array $ctx): array
    {
        $project = $ctx['project'];
        if ($check === 'threat_model') {
            // S13-6: verde si el modelo de amenazas está aprobado; si la organización no lo exige, no bloquea.
            $model = ThreatModel::where('project_id', $project->id)->first();
            $required = $this->requireThreatModel[(string) $project->org_id] ??= (bool) app(OrgSettings::class)->get('delivery')['require_threat_model'];

            return match (true) {
                $model?->isApproved() => ['state' => 'cumple', 'detail' => 'Aprobado por '.($model->approver?->name ?? 'alguien').' el '.$model->approved_at->format('d/m')],
                $required => ['state' => 'falla', 'detail' => $model ? 'El modelo de amenazas está por aprobar (la organización lo exige)' : 'Falta el modelo de amenazas (la organización lo exige)'],
                default => ['state' => 'cumple', 'detail' => ($model ? 'Modelo por aprobar' : 'Sin modelo de amenazas').' · la organización no lo exige'],
            };
        }
        if (! in_array($check, ['no_critical', 'standard_complete'], true)) {
            return ['state' => 'proximo', 'detail' => 'Llega en '.config("lifecycle.security.{$check}.1", 'S13').'; todavía no bloquea'];
        }
        if (! $project->apply_delivery_standard) {
            return ['state' => 'cumple', 'detail' => 'El proyecto no aplica el Estándar mínimo'];
        }
        $eval = $this->standardCache[$project->id] ??= app(Standard::class)->evaluate($project, $this->inProgressVersion($project));
        $forced = $eval['override'] ? ' · entrega forzada por '.$eval['override']['by'] : '';

        if ($check === 'no_critical') {
            $names = ['critica' => 'crítica', 'alta' => 'alta', 'media' => 'media'];

            return match (true) {
                $eval['blocking_count'] === 0 => ['state' => 'cumple', 'detail' => 'Ningún hallazgo abierto de prioridad '.$names[$eval['block_from']].' o mayor'],
                $eval['override'] !== null => ['state' => 'cumple', 'detail' => "{$eval['blocking_count']} hallazgos abiertos{$forced}"],
                default => ['state' => 'falla', 'detail' => ($eval['blocking_count'] === 1 ? '1 hallazgo abierto' : "{$eval['blocking_count']} hallazgos abiertos").' de prioridad '.$names[$eval['block_from']].' o mayor'],
            };
        }

        $version = $eval['version'] ? "Versión {$eval['version']['name']}: " : '';

        return match (true) {
            $eval['light'] === 'verde' => ['state' => 'cumple', 'detail' => "{$version}{$eval['pass_count']} de {$eval['total']} puntos cumplen"],
            $eval['override'] !== null => ['state' => 'cumple', 'detail' => "{$version}{$eval['pass_count']} de {$eval['total']}{$forced}"],
            default => ['state' => $eval['light'] === 'rojo' ? 'falla' : 'pendiente', 'detail' => "{$version}{$eval['pass_count']} de {$eval['total']} puntos cumplen"],
        };
    }

    /** La versión «En curso» más próxima (la misma que elige el Estándar mínimo antes de mirar las planificadas). */
    private function inProgressVersion(Project $project): ?Version
    {
        $version = $this->versionCache[$project->id] ??= Version::where('project_id', $project->id)->where('status', 'en_curso')->orderByRaw('release_on is null, release_on')->first() ?? false;

        return $version ?: null;
    }

    /** Datos que comparten las comprobaciones (se leen una sola vez). */
    private function context(Project $project): array
    {
        return ['project' => $project, 'repo' => Repository::where('project_id', $project->id)->first()];
    }

    /** @return array{state: string, detail: string} */
    private function ciGreen(array $ctx): array
    {
        $repo = $ctx['repo'];
        if (! $repo) {
            return ['state' => 'falla', 'detail' => 'Conecta el repositorio en Código (GitHub)'];
        }
        $run = CiRun::where('repository_id', $repo->id)->where('branch', $repo->default_branch)->where('result', '!=', 'en_curso')->orderByDesc('started_at')->orderByDesc('number')->first();

        return match (true) {
            ! $run => ['state' => 'falla', 'detail' => "Todavía no hay ejecuciones del CI en {$repo->default_branch}"],
            $run->result === 'correcto' => ['state' => 'cumple', 'detail' => "Ejecución #{$run->number} correcta en {$repo->default_branch}"],
            default => ['state' => 'falla', 'detail' => "La última ejecución en {$repo->default_branch} (#{$run->number}) no pasó"],
        };
    }

    /** @return array{state: string, detail: string} */
    private function deployedOk(array $ctx, string $kind, string $label): array
    {
        $envIds = Environment::where('project_id', $ctx['project']->id)->where('kind', $kind)->pluck('id');
        $last = Deployment::whereIn('environment_id', $envIds)->orderByDesc('deployed_at')->orderByDesc('id')->first();

        return match (true) {
            ! $last => ['state' => 'falla', 'detail' => "Todavía no hay despliegues en {$label}"],
            $last->status === 'correcto' => ['state' => 'cumple', 'detail' => "{$last->version_label} en {$label} desde el {$last->deployed_at->format('d/m')}"],
            default => ['state' => 'falla', 'detail' => "El último despliegue en {$label} ({$last->version_label}) quedó {$last->status}"],
        };
    }

    /** @return array{state: string, detail: string} */
    private function versionDone(array $ctx): array
    {
        $version = $this->inProgressVersion($ctx['project']);
        if (! $version) {
            return ['state' => 'falla', 'detail' => 'No hay una versión «En curso» en Versiones'];
        }
        /** @var Collection<int, Issue> $issues */
        $issues = Issue::with('status:id,category')->where('version_id', $version->id)->get(['id', 'status_id']);
        $done = $issues->filter(fn (Issue $i) => $i->status->category === 'terminado')->count();

        return $issues->isNotEmpty() && $done === $issues->count()
            ? ['state' => 'cumple', 'detail' => "Versión {$version->name}: {$done} de {$issues->count()} terminadas"]
            : ['state' => 'falla', 'detail' => "Versión {$version->name}: {$done} de {$issues->count()} terminadas"];
    }

    private function newPhase(Project $project, string $name, int $position, string $status): LifecyclePhase
    {
        $phase = new LifecyclePhase(['project_id' => $project->id, 'name' => $name, 'position' => $position, 'status' => $status, 'started_at' => $status === 'en_curso' ? now() : null]);
        $phase->org_id = $project->org_id;
        $phase->save();

        return $phase;
    }

    private function newGate(LifecyclePhase $phase, string $kind, ?string $check, ?string $name, int $position): LifecycleGate
    {
        $name = match ($kind) {
            'auto' => config("lifecycle.checks.$check"),
            'security' => config("lifecycle.security.$check.0"),
            default => trim((string) $name),
        };
        if (! in_array($kind, LifecycleGate::KINDS, true) || ! $name) {
            $this->fail('Una de las puertas no es válida: revisa su tipo y nombre.');
        }

        $gate = new LifecycleGate(['phase_id' => $phase->id, 'kind' => $kind, 'check_key' => $kind === 'manual' ? null : $check, 'name' => mb_substr($name, 0, 120), 'position' => $position]);
        $gate->org_id = $phase->org_id;
        $gate->save();

        return $gate;
    }

    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['lifecycle' => $message]);
    }
}

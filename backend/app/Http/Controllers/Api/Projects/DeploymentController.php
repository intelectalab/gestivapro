<?php

namespace App\Http\Controllers\Api\Projects;

use App\Models\Deployment;
use App\Models\Environment;
use App\Models\Project;
use App\Models\Version;
use App\Support\Audit\AuditLogger;
use App\Support\Auth\MfaService;
use App\Support\Delivery\DeploymentRegistry;
use App\Support\Delivery\Standard;
use App\Support\Projects\Activities;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Proyecto · Ciclo de vida · Entornos y despliegues: qué versión está en cada entorno.
 * Lo ve todo el que ve el proyecto (también el cliente). Registrar en Desarrollo o Staging pide
 * «Registrar despliegues»; en Producción, «Desplegar a Producción» y el código del segundo factor.
 */
class DeploymentController extends ProjectBaseController
{
    public function index(Request $request, Project $project, DeploymentRegistry $registry, MfaService $mfa): JsonResponse
    {
        $this->authorizeProject($project);
        $user = $request->user()->load('mfa');
        $environments = Environment::where('project_id', $project->id)->orderBy('position')->get();
        $history = Deployment::with(['environment:id,name,kind', 'version:id,name'])->where('project_id', $project->id)->orderByDesc('deployed_at')->orderByDesc('id')->limit(50)->get();

        return response()->json(['data' => [
            'environments' => $environments->map(function (Environment $e) use ($registry) {
                $current = $registry->current($e);

                return [
                    'id' => $e->id,
                    'name' => $e->name,
                    'kind' => $e->kind,
                    'current' => $current ? ['version' => $current->version_label, 'at' => $current->deployed_at->toIso8601String(), 'by' => $current->deployed_by_name ?? 'Sistema', 'source' => $current->source] : null,
                ];
            })->values(),
            'history' => $history->map(fn (Deployment $d) => [
                'id' => $d->id,
                'environment' => $d->environment->name,
                'environment_kind' => $d->environment->kind,
                'version' => $d->version_label,
                'version_name' => $d->version?->name,
                'commit' => $d->commit_sha ? substr($d->commit_sha, 0, 7) : null,
                'artifact_sha256' => $d->artifact_sha256,
                'source' => $d->source,
                'status' => $d->status,
                'notes' => $d->notes,
                'by' => $d->deployed_by_name ?? 'Sistema',
                'at' => $d->deployed_at->toIso8601String(),
                'mfa' => $d->mfa_confirmed,
                'signature_ok' => $registry->isValid($d),
            ])->values(),
            'versions' => Version::where('project_id', $project->id)->whereIn('status', ['planificada', 'en_curso', 'liberada'])->orderByDesc('id')->get(['id', 'name']),
            'can' => [
                'deploy' => $this->projects->can($user, $project, 'deploy') && ! $project->isArchived(),
                'deploy_prod' => $this->projects->can($user, $project, 'deploy_prod') && ! $project->isArchived(),
                'manage' => $this->projects->can($user, $project, 'manage') && ! $project->isArchived(),
            ],
            'mfa_enabled' => $user->mfa?->enabled_at !== null,
        ]]);
    }

    public function store(Request $request, Project $project, DeploymentRegistry $registry, MfaService $mfa, AuditLogger $audit): JsonResponse
    {
        $this->authorizeChange($project, 'view');
        $data = $request->validate([
            'environment_id' => ['required', 'integer'],
            'version_id' => ['nullable', 'integer'],
            'version_label' => ['required_without:version_id', 'nullable', 'string', 'max:60', 'regex:/^[0-9A-Za-z][0-9A-Za-z._+-]*$/'],
            'commit_sha' => ['nullable', 'string', 'regex:/^[0-9a-fA-F]{7,40}$/'],
            'artifact_sha256' => ['nullable', 'string', 'regex:/^[0-9a-fA-F]{64}$/'],
            'notes' => ['nullable', 'string', 'max:500'],
            'code' => ['nullable', 'string', 'max:20'],
        ], [
            'version_label.required_without' => 'Elige una versión o escribe cuál se instaló.',
            'version_label.regex' => 'La versión solo lleva letras, números, puntos y guiones (por ejemplo 2.4-rc1).',
            'commit_sha.regex' => 'El commit son de 7 a 40 caracteres hexadecimales.',
            'artifact_sha256.regex' => 'La huella SHA-256 son 64 caracteres hexadecimales.',
        ]);

        $environment = Environment::where('project_id', $project->id)->find($data['environment_id']);
        if (! $environment) {
            return response()->json(['message' => 'Ese entorno no es de este proyecto.', 'errors' => ['environment_id' => ['Ese entorno no es de este proyecto.']]], 422);
        }
        $version = ! empty($data['version_id']) ? Version::where('project_id', $project->id)->find($data['version_id']) : null;
        if (! empty($data['version_id']) && ! $version) {
            return response()->json(['message' => 'Esa versión no es de este proyecto.', 'errors' => ['version_id' => ['Esa versión no es de este proyecto.']]], 422);
        }

        $user = $request->user()->load('mfa');
        $production = $environment->isProduction();
        if (! $this->projects->can($user, $project, $production ? 'deploy_prod' : 'deploy')) {
            return response()->json(['message' => $production ? 'Solo quien tiene «Desplegar a Producción» puede registrar un despliegue en Producción.' : 'No tienes permiso para registrar despliegues.'], 403);
        }
        if ($production && $project->apply_delivery_standard) {
            // S5-9: con el semáforo en rojo o hallazgos que bloquean no se pasa a Producción, salvo entrega forzada.
            $standard = app(Standard::class);
            $eval = $standard->evaluate($project, $version);
            if (! $standard->allowsProduction($eval)) {
                $why = $eval['blocking_count'] > 0 ? "{$eval['blocking_count']} hallazgos abiertos que bloquean" : 'puntos del Estándar mínimo que fallan ('.collect($eval['items'])->where('result', 'falla')->pluck('code')->implode(', ').')';

                return response()->json(['message' => "No se puede pasar a Producción: hay {$why}. Corrígelos o pide a quien tiene «Forzar entrega» que la fuerce con motivo en Entrega."], 422);
            }
        }
        if ($production) {
            if ($user->mfa?->enabled_at === null) {
                return response()->json(['message' => 'Para registrar un despliegue a Producción activa el segundo factor en Mi cuenta.', 'errors' => ['code' => ['Activa el segundo factor en Mi cuenta.']]], 422);
            }
            if (empty($data['code']) || ! $mfa->verifyLogin($user, $data['code'])) {
                $audit->record('deploy.mfa_failed', "Código de segundo factor incorrecto al desplegar en Producción ({$project->key})", $project);

                return response()->json(['message' => 'El código del segundo factor no es correcto.', 'errors' => ['code' => ['El código no es correcto o ya se usó.']]], 422);
            }
        }

        $deployment = $registry->record($project, $environment, [
            'version_label' => $data['version_label'] ?? $version->name,
            'version_id' => $version?->id,
            'commit_sha' => $data['commit_sha'] ?? null,
            'artifact_sha256' => $data['artifact_sha256'] ?? null,
            'notes' => $data['notes'] ?? null,
        ], $user, $production);
        if ($production) {
            $audit->record('deploy.production', "Registró el despliegue de {$deployment->version_label} en Producción ({$project->key})", $deployment, null, ['version' => $deployment->version_label, 'commit' => $deployment->commit_sha, 'sha256' => $deployment->artifact_sha256]);
        }

        return response()->json(['data' => ['id' => $deployment->id], 'message' => "Despliegue de {$deployment->version_label} en {$environment->name} registrado."], 201);
    }

    /** Marca un despliegue como fallido o revertido (o lo devuelve a correcto). Lo firmado no cambia. */
    public function update(Request $request, Project $project, int $deployment, AuditLogger $audit): JsonResponse
    {
        $this->authorizeChange($project, 'view');
        $model = Deployment::with('environment')->where('project_id', $project->id)->findOrFail($deployment);
        if (! $this->projects->can($request->user(), $project, $model->environment->isProduction() ? 'deploy_prod' : 'deploy')) {
            return response()->json(['message' => 'No tienes permiso para cambiar este despliegue.'], 403);
        }
        $data = $request->validate(['status' => ['required', Rule::in(Deployment::STATUSES)]]);
        $before = $model->status;
        $model->forceFill(['status' => $data['status'], 'status_changed_by' => $request->user()->id, 'status_changed_at' => now()])->save();

        Activities::log($project, null, 'deploy.status', "Marcó el despliegue de {$model->version_label} en {$model->environment->name} como {$data['status']}");
        $audit->record('deploy.status', "Cambió el despliegue de {$model->version_label} en {$model->environment->name} ({$project->key})", $model, ['estado' => $before], ['estado' => $data['status']]);

        return response()->json(['message' => 'Despliegue actualizado.']);
    }

    public function storeEnvironment(Request $request, Project $project): JsonResponse
    {
        $this->authorizeChange($project, 'manage');
        $data = $request->validate(['name' => ['required', 'string', 'min:2', 'max:60'], 'kind' => ['required', Rule::in(Environment::KINDS)]]);
        if (Environment::where('project_id', $project->id)->whereRaw('lower(name) = ?', [mb_strtolower($data['name'])])->exists()) {
            return response()->json(['message' => 'Ya hay un entorno con ese nombre.', 'errors' => ['name' => ['Ya hay un entorno con ese nombre.']]], 422);
        }
        $position = (int) Environment::where('project_id', $project->id)->max('position') + 1;
        $env = Environment::create(['project_id' => $project->id, 'name' => trim($data['name']), 'kind' => $data['kind'], 'position' => $position]);
        Activities::log($project, null, 'deploy.environment', "Agregó el entorno {$env->name}");

        return response()->json(['message' => "Entorno {$env->name} agregado."], 201);
    }

    public function destroyEnvironment(Project $project, int $environment): JsonResponse
    {
        $this->authorizeChange($project, 'manage');
        $env = Environment::where('project_id', $project->id)->findOrFail($environment);
        if (Deployment::where('environment_id', $env->id)->exists()) {
            return response()->json(['message' => 'Ese entorno ya tiene despliegues registrados: no se puede quitar.'], 422);
        }
        $env->delete();
        Activities::log($project, null, 'deploy.environment', "Quitó el entorno {$env->name}");

        return response()->json(['message' => 'Entorno quitado.']);
    }
}

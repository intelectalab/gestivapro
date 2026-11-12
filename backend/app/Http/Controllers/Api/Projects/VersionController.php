<?php

namespace App\Http\Controllers\Api\Projects;

use App\Models\Deployment;
use App\Models\Issue;
use App\Models\Project;
use App\Models\RepoRelease;
use App\Models\Version;
use App\Support\Delivery\ReleaseGate;
use App\Support\Projects\Activities;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Proyecto · Versiones: versiones con su fecha de entrega y estado (Planificada, En curso, Liberada,
 * Cancelada). Las ve todo el que ve el proyecto (también el cliente); las cambia quien administra.
 * En S3 se libera sin revisar el Estándar mínimo; ese bloqueo llega en S5.
 */
class VersionController extends ProjectBaseController
{
    public function index(Project $project): JsonResponse
    {
        $this->authorizeProject($project);
        $versions = Version::with('releaser:id,name')->where('project_id', $project->id)->orderByRaw('release_on is null, release_on desc')->orderByDesc('id')->get();
        $counts = Issue::whereIn('issues.version_id', $versions->pluck('id'))
            ->join('workflow_states', 'workflow_states.id', '=', 'issues.status_id')
            ->selectRaw("issues.version_id, count(*) as total, sum(case when workflow_states.category = 'terminado' then 1 else 0 end) as done")
            ->groupBy('issues.version_id')->get()->keyBy('version_id');
        $tags = RepoRelease::whereIn('version_id', $versions->pluck('id'))->get(['version_id', 'tag'])->groupBy('version_id');
        $deployed = Deployment::with('environment:id,name,kind')->whereIn('version_id', $versions->pluck('id'))->where('status', 'correcto')->get(['version_id', 'environment_id'])->groupBy('version_id');

        return response()->json(['data' => $versions->map(fn (Version $v) => [
            'id' => $v->id,
            'name' => $v->name,
            'description' => $v->description,
            'release_on' => $v->release_on?->toDateString(),
            'status' => $v->status,
            'released_at' => $v->released_at?->toIso8601String(),
            'released_by' => $v->releaser?->name,
            'issues' => (int) ($counts[$v->id]->total ?? 0),
            'issues_done' => (int) ($counts[$v->id]->done ?? 0),
            'tags' => ($tags[$v->id] ?? collect())->pluck('tag')->values(),
            'environments' => ($deployed[$v->id] ?? collect())->pluck('environment.name')->unique()->values(),
        ])->values()]);
    }

    public function store(Request $request, Project $project): JsonResponse
    {
        $this->authorizeChange($project, 'manage');
        $data = $request->validate($this->rules(true));
        if (Version::where('project_id', $project->id)->where('name', $data['name'])->exists()) {
            return response()->json(['message' => 'Ya existe una versión con ese nombre.', 'errors' => ['name' => ['Ya existe una versión con ese nombre.']]], 422);
        }
        $version = Version::create(['project_id' => $project->id, 'status' => $data['status'] ?? 'planificada'] + $data);
        Activities::log($project, null, 'version.create', "Creó la versión {$version->name}");

        return response()->json(['data' => ['id' => $version->id], 'message' => "Versión {$version->name} creada."], 201);
    }

    public function update(Request $request, Project $project, int $version): JsonResponse
    {
        $this->authorizeChange($project, 'manage');
        $model = Version::where('project_id', $project->id)->findOrFail($version);
        $data = $request->validate($this->rules(false));
        if (isset($data['name']) && Version::where('project_id', $project->id)->where('name', $data['name'])->whereKeyNot($model->id)->exists()) {
            return response()->json(['message' => 'Ya existe una versión con ese nombre.', 'errors' => ['name' => ['Ya existe una versión con ese nombre.']]], 422);
        }

        $before = $model->status;
        // S29 (ENT-04): en un proyecto con la compuerta de entrega, liberar exige los expedientes y la evidencia F3/F4.
        if (($data['status'] ?? null) === 'liberada' && $before !== 'liberada' && ($problems = app(ReleaseGate::class)->problems($project, $model)) !== []) {
            return response()->json(['message' => 'No se puede liberar todavía: '.implode(' ', $problems), 'errors' => ['status' => $problems]], 422);
        }
        $model->fill($data);
        if (isset($data['status']) && $data['status'] !== $before) {
            $model->forceFill($data['status'] === 'liberada' ? ['released_at' => now(), 'released_by' => $request->user()->id] : ['released_at' => null, 'released_by' => null]);
        }
        $model->save();

        if ($model->wasChanged('status') && $model->status === 'liberada') {
            app(ReleaseGate::class)->record($project, $model, $request->user());
        }
        if ($model->wasChanged('status')) {
            $labels = ['planificada' => 'Planificada', 'en_curso' => 'En curso', 'liberada' => 'Liberada', 'cancelada' => 'Cancelada'];
            Activities::log($project, null, 'version.status', "Pasó la versión {$model->name} a «{$labels[$model->status]}»");
        } elseif ($model->wasChanged()) {
            Activities::log($project, null, 'version.update', "Cambió la versión {$model->name}");
        }

        return response()->json(['message' => 'Versión guardada.']);
    }

    public function destroy(Project $project, int $version): JsonResponse
    {
        $this->authorizeChange($project, 'manage');
        $model = Version::where('project_id', $project->id)->findOrFail($version);
        if ($model->status === 'liberada' || Deployment::where('version_id', $model->id)->exists()) {
            return response()->json(['message' => 'Una versión liberada o ya desplegada no se elimina: puedes cancelarla.'], 422);
        }
        $model->delete();
        Activities::log($project, null, 'version.delete', "Eliminó la versión {$model->name}; sus incidencias quedaron sin versión");

        return response()->json(['message' => 'Versión eliminada. Sus incidencias quedaron sin versión.']);
    }

    /** @return array<string, mixed> */
    private function rules(bool $creating): array
    {
        return [
            'name' => [$creating ? 'required' : 'sometimes', 'string', 'max:40', 'regex:/^[0-9A-Za-z][0-9A-Za-z._ -]*$/'],
            'description' => ['nullable', 'string', 'max:500'],
            'release_on' => ['nullable', 'date_format:Y-m-d'],
            'status' => ['sometimes', Rule::in(Version::STATUSES)],
        ];
    }
}

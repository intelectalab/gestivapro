<?php

namespace App\Http\Controllers\Api\Projects;

use App\Models\Issue;
use App\Models\Project;
use App\Models\Sprint;
use App\Support\Projects\Activities;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Backlog y sprints: crear, iniciar y cerrar sprints. Solo uno puede estar activo. */
class SprintController extends ProjectBaseController
{
    public function store(Request $request, Project $project): JsonResponse
    {
        $this->authorizeProject($project, 'manage');
        if (! $project->usesSprints()) {
            return response()->json(['message' => 'Este proyecto no usa sprints. Cámbiale la metodología a Scrum en Configuración.'], 422);
        }
        $data = $request->validate(['name' => ['nullable', 'string', 'max:80'], 'goal' => ['nullable', 'string', 'max:255']]);
        $n = Sprint::where('project_id', $project->id)->count() + 1;
        $sprint = Sprint::create(['project_id' => $project->id, 'name' => ($data['name'] ?? null) ?: "Sprint {$n}", 'goal' => $data['goal'] ?? null, 'status' => 'planificado']);
        Activities::log($project, null, 'sprint.create', "Creó {$sprint->name}");

        return response()->json(['data' => ['id' => $sprint->id], 'message' => 'Sprint creado.'], 201);
    }

    /**
     * Cambia nombre y objetivo, o inicia (start) o cierra (close) el sprint. Al cerrar, lo que no
     * terminó pasa al backlog o al sprint indicado.
     */
    public function update(Request $request, Project $project, int $sprint): JsonResponse
    {
        $this->authorizeProject($project, 'manage');
        $model = Sprint::where('project_id', $project->id)->findOrFail($sprint);
        $data = $request->validate([
            'action' => ['nullable', 'in:start,close'],
            'name' => ['sometimes', 'string', 'max:80'],
            'goal' => ['nullable', 'string', 'max:255'],
            'move_to_sprint_id' => ['nullable', 'integer'],
        ]);

        if (($data['action'] ?? null) === 'start') {
            if ($model->status !== 'planificado') {
                return response()->json(['message' => 'Ese sprint ya se inició.'], 422);
            }
            if (Sprint::where('project_id', $project->id)->where('status', 'activo')->exists()) {
                return response()->json(['message' => 'Ya hay un sprint activo. Ciérralo antes de iniciar otro.'], 422);
            }
            $model->update(['status' => 'activo', 'starts_on' => today(), 'ends_on' => today()->addDays($project->sprint_days - 1)]);
            Activities::log($project, null, 'sprint.start', "Inició {$model->name}");

            return response()->json(['message' => "{$model->name} iniciado. Termina el {$model->ends_on->format('d/m')}."]);
        }

        if (($data['action'] ?? null) === 'close') {
            if ($model->status !== 'activo') {
                return response()->json(['message' => 'Solo se cierra el sprint activo.'], 422);
            }
            $target = ! empty($data['move_to_sprint_id']) ? Sprint::where('project_id', $project->id)->where('status', 'planificado')->findOrFail($data['move_to_sprint_id']) : null;

            $moved = DB::transaction(function () use ($model, $target): int {
                $moved = Issue::where('sprint_id', $model->id)
                    ->whereHas('status', fn ($q) => $q->where('category', '!=', 'terminado'))
                    ->update(['sprint_id' => $target?->id]);
                $model->update(['status' => 'cerrado', 'closed_at' => now(), 'ends_on' => $model->ends_on ?? today()]);

                return $moved;
            });
            Activities::log($project, null, 'sprint.close', "Cerró {$model->name}: {$moved} incidencias sin terminar pasaron ".($target ? "a {$target->name}" : 'al backlog'));

            return response()->json(['message' => "Sprint cerrado. {$moved} incidencias sin terminar pasaron ".($target ? "a {$target->name}." : 'al backlog.')]);
        }

        $model->update(array_intersect_key($data, array_flip(['name', 'goal'])));

        return response()->json(['message' => 'Sprint guardado.']);
    }

    public function destroy(Project $project, int $sprint): JsonResponse
    {
        $this->authorizeProject($project, 'manage');
        $model = Sprint::where('project_id', $project->id)->findOrFail($sprint);
        if ($model->status !== 'planificado') {
            return response()->json(['message' => 'Solo se elimina un sprint que no empezó.'], 422);
        }
        Issue::where('sprint_id', $model->id)->update(['sprint_id' => null]);
        $model->delete();
        Activities::log($project, null, 'sprint.delete', "Eliminó {$model->name}; sus incidencias volvieron al backlog");

        return response()->json(['message' => 'Sprint eliminado. Sus incidencias volvieron al backlog.']);
    }
}

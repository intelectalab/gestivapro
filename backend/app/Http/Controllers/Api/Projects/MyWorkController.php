<?php

namespace App\Http\Controllers\Api\Projects;

use App\Models\Finding;
use App\Models\Issue;
use App\Models\IssueType;
use App\Support\Audit\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Mi trabajo (incidencias asignadas en todos mis proyectos) y Configuración · Tipos de incidencia. */
class MyWorkController extends ProjectBaseController
{
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $visible = $this->projects->visibleQuery($user)->pluck('id');

        $issues = Issue::with(['project:id,key,name', 'status:id,name,category', 'type:id,name'])
            ->whereIn('project_id', $visible)
            ->where('assignee_id', $user->id)
            ->whereHas('status', fn ($q) => $q->where('category', '!=', 'terminado'))
            ->orderByRaw('due_on is null, due_on')->orderByRaw("case priority when 'critica' then 0 when 'alta' then 1 when 'media' then 2 else 3 end")
            ->limit(200)->get();

        // Hallazgos abiertos asignados a la persona, solo en proyectos donde puede ver la seguridad.
        $secProjects = $this->projects->visibleQuery($user)->get()->filter(fn ($p) => $this->projects->can($user, $p, 'sec_view'))->pluck('id');
        $findings = Finding::whereIn('project_id', $secProjects)->where('assignee_id', $user->id)->whereIn('status', Finding::OPEN)->count();

        $today = today();

        return response()->json(['data' => [
            'issues' => $issues->map(fn (Issue $i) => [
                'project_key' => $i->project->key,
                'project' => $i->project->name,
                'number' => $i->number,
                'key' => $i->project->key.'-'.$i->number,
                'title' => $i->title,
                'priority' => $i->priority,
                'status' => $i->status->name,
                'status_category' => $i->status->category,
                'due_on' => $i->due_on?->toDateString(),
                'type' => $i->type->name,
            ])->values(),
            'counts' => [
                'assigned' => $issues->count(),
                'due_today' => $issues->filter(fn ($i) => $i->due_on?->isSameDay($today))->count(),
                'this_week' => $issues->filter(fn ($i) => $i->due_on && $i->due_on->between($today, $today->copy()->endOfWeek()))->count(),
                'overdue' => $issues->filter(fn ($i) => $i->due_on && $i->due_on->lt($today))->count(),
                'findings' => $findings,
            ],
        ]]);
    }

    public function types(): JsonResponse
    {
        return response()->json(['data' => IssueType::orderBy('position')->get(['id', 'key', 'name', 'color', 'active'])]);
    }

    public function updateType(Request $request, int $type, AuditLogger $audit): JsonResponse
    {
        $model = IssueType::findOrFail($type);
        $data = $request->validate(['name' => ['sometimes', 'string', 'max:40'], 'color' => ['sometimes', 'regex:/^#[0-9a-fA-F]{6}$/'], 'active' => ['sometimes', 'boolean']]);
        if (($data['active'] ?? true) === false && IssueType::where('active', true)->count() <= 1) {
            return response()->json(['message' => 'Debe quedar al menos un tipo activo.'], 422);
        }
        $before = $model->only(array_keys($data));
        $model->update($data);
        $audit->record('issue_type.update', "Cambió el tipo de incidencia {$model->name}", $model, $before, $model->only(array_keys($data)));

        return response()->json(['message' => 'Tipo guardado. Las incidencias que ya lo usan no cambian.']);
    }
}

<?php

namespace App\Http\Controllers\Api\Projects;

use App\Models\Finding;
use App\Models\Issue;
use App\Models\IssueType;
use App\Models\Project;
use App\Models\Sprint;
use App\Support\Reports\Reports;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Proyecto · Informes (S8): burndown del sprint (con la foto diaria; si no, aproximado), velocidad por
 * sprint cerrado, incidencias por tipo (abiertas y cerradas) y hallazgos por prioridad (con «Ver seguridad»).
 */
class ProjectReportsController extends ProjectBaseController
{
    public function show(Request $request, Project $project, Reports $reports): JsonResponse
    {
        $this->authorizeProject($project);
        $sprintId = $request->integer('sprint_id') ?: null;
        $sprints = Sprint::where('project_id', $project->id)->orderBy('starts_on')->orderBy('id')->get();
        $current = $sprintId ? $sprints->firstWhere('id', $sprintId) : ($sprints->firstWhere('status', 'activo') ?? $sprints->where('status', 'cerrado')->last());
        if ($sprintId && ! $current) {
            return response()->json(['message' => 'Ese sprint no es de este proyecto.'], 404);
        }
        $types = IssueType::pluck('name', 'id');
        $byType = Issue::where('issues.project_id', $project->id)->join('workflow_states', 'workflow_states.id', '=', 'issues.status_id')->whereNull('issues.deleted_at')
            ->selectRaw("issues.type_id, sum(case when workflow_states.category = 'terminado' then 0 else 1 end) as open, sum(case when workflow_states.category = 'terminado' then 1 else 0 end) as closed")
            ->groupBy('issues.type_id')->get()->map(fn ($r) => ['type' => $types[$r->type_id] ?? '—', 'open' => (int) $r->open, 'closed' => (int) $r->closed])->values();
        $sec = $this->projects->can($request->user(), $project, 'sec_view');

        return response()->json(['data' => [
            'sprints' => $sprints->map(fn (Sprint $s) => ['id' => $s->id, 'name' => $s->name, 'status' => $s->status])->values(),
            'sprint' => $current ? ['id' => $current->id, 'name' => $current->name, 'start_on' => $current->starts_on?->toDateString(), 'end_on' => $current->ends_on?->toDateString()] : null,
            'burndown' => $current ? $reports->burndown($current) : null,
            'velocity' => $sprints->where('status', 'cerrado')->values()->map(fn (Sprint $s) => ['label' => $s->name, 'value' => $reports->sprintPoints($s)[1]])->values(),
            'by_type' => $byType,
            'security' => $sec ? collect(['critica' => 'Crítica', 'alta' => 'Alta', 'media' => 'Media', 'baja' => 'Baja'])->map(fn ($n, $k) => ['label' => $n, 'value' => Finding::where('project_id', $project->id)->whereIn('status', Finding::OPEN)->where('priority', $k)->count(), 'tone' => $k])->values() : null,
        ]]);
    }
}

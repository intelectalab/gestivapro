<?php

namespace App\Http\Controllers\Api\Projects;

use App\Http\Controllers\Controller;
use App\Models\Issue;
use App\Models\Project;
use App\Support\Projects\ProjectAccess;

/**
 * Base de los controladores de un proyecto. Si la persona no puede ver el proyecto se responde
 * «no encontrado» (no se confirma que exista); si lo ve pero le falta el permiso, «prohibido».
 */
abstract class ProjectBaseController extends Controller
{
    public function __construct(protected readonly ProjectAccess $projects) {}

    protected function authorizeProject(Project $project, string $permission = 'view'): void
    {
        $user = request()->user();

        if (! $this->projects->can($user, $project, 'view')) {
            abort(response()->json(['message' => 'No encontramos ese proyecto.'], 404));
        }
        if ($permission !== 'view' && ! $this->projects->can($user, $project, $permission)) {
            $message = $project->isArchived() ? 'El proyecto está archivado: es de solo lectura.' : 'No tienes permiso para hacer esto en el proyecto.';
            abort(response()->json(['message' => $message], 403));
        }
    }

    /** Para cambios que no se permiten en un proyecto archivado (aunque se tenga «Administrar»). */
    protected function authorizeChange(Project $project, string $permission): void
    {
        $this->authorizeProject($project, $permission);
        if ($project->isArchived()) {
            abort(response()->json(['message' => 'El proyecto está archivado: es de solo lectura.'], 403));
        }
    }

    /** Puede editar la incidencia: con «Editar todas», o con «Crear» si es suya (responsable o autor). */
    protected function authorizeIssueEdit(Project $project, Issue $issue): void
    {
        $user = request()->user();
        $this->authorizeProject($project);

        $own = in_array($user->id, [$issue->assignee_id, $issue->reporter_id], true);
        if (! $this->projects->can($user, $project, 'edit_all') && ! ($own && $this->projects->can($user, $project, 'create'))) {
            abort(response()->json(['message' => $project->isArchived() ? 'El proyecto está archivado: es de solo lectura.' : 'Solo puedes editar tus incidencias.'], 403));
        }
    }

    /** Busca la incidencia por número dentro del proyecto (nunca por id global). */
    protected function findIssue(Project $project, int $number): Issue
    {
        $issue = Issue::where('project_id', $project->id)->where('number', $number)->first();
        if (! $issue) {
            abort(response()->json(['message' => 'No encontramos esa incidencia.'], 404));
        }
        $issue->setRelation('project', $project);

        return $issue;
    }
}

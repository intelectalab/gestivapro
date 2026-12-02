<?php

namespace App\Http\Controllers\Api\Projects;

use App\Models\Project;
use App\Support\Audit\AuditLogger;
use App\Support\Sbom\Technologies;
use Illuminate\Http\JsonResponse;

/**
 * S40 · Seguridad › Componentes › Tecnologías y versiones. Ver: quien ve la seguridad del proyecto. Revisar de nuevo
 * (y abrir o cerrar los hallazgos de versiones): quien lanza escaneos.
 */
class TechnologyController extends ProjectBaseController
{
    public function index(Project $project, Technologies $technologies): JsonResponse
    {
        $this->authorizeProject($project, 'sec_view');

        return response()->json(['data' => [
            'rows' => array_map(fn ($r) => array_diff_key($r, ['asset_id' => 1]), $technologies->forProject($project)),
            'statuses' => Technologies::STATUS,
            'priorities' => Technologies::PRIORITY,
            'can' => ['refresh' => ! $project->isArchived() && $this->projects->can(request()->user(), $project, 'sec_scan')],
        ]]);
    }

    public function refresh(Project $project, Technologies $technologies, AuditLogger $audit): JsonResponse
    {
        $this->authorizeChange($project, 'sec_scan');
        $r = $technologies->refresh($project);
        $audit->record('security.technologies', "Revisó las versiones de las tecnologías de {$project->key}", $project, null, ['abiertos' => $r['opened'], 'cerrados' => $r['closed']]);

        return response()->json(['message' => 'Versiones revisadas: '.count($r['rows']).' tecnologías, '.$r['opened'].' hallazgos nuevos y '.$r['closed'].' cerrados.']);
    }
}

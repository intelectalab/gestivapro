<?php

namespace App\Http\Controllers\Api\Projects;

use App\Models\Finding;
use App\Models\Project;
use App\Models\Repository;
use App\Support\Ai\AiRisk;
use App\Support\Ai\Assistant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use RuntimeException;

/**
 * S12 · Riesgo del código hecho con IA (por repositorio del proyecto) y sugerencia del asistente
 * en un hallazgo. El asistente solo propone: copiar la sugerencia a la incidencia lo hace la persona.
 */
class AiController extends ProjectBaseController
{
    public function risk(Request $request, Project $project, AiRisk $risk): JsonResponse
    {
        $this->authorizeProject($project, 'code_view');
        $f = $request->validate(['days' => ['nullable', Rule::in([30, 90])], 'repository_id' => ['nullable', 'integer']]);
        $repos = Repository::where('project_id', $project->id)->orderBy('id')->get();
        $repo = ! empty($f['repository_id']) ? $repos->firstWhere('id', (int) $f['repository_id']) : $repos->first();
        if (! $repo) {
            return response()->json(['data' => ['repositories' => [], 'risk' => null, 'weights' => AiRisk::WEIGHTS]]);
        }

        return response()->json(['data' => [
            'repositories' => $repos->map(fn (Repository $r) => ['id' => $r->id, 'name' => $r->owner.'/'.$r->name])->values(),
            'risk' => $risk->evaluate($project, $repo, (int) ($f['days'] ?? 30)),
            'weights' => AiRisk::WEIGHTS,
        ]]);
    }

    public function suggest(Request $request, Project $project, int $finding, Assistant $assistant): JsonResponse
    {
        $this->authorizeProject($project, 'sec_triage');
        $model = Finding::with('issue:id,project_id,number')->where('project_id', $project->id)->find($finding);
        if (! $model) {
            return response()->json(['message' => 'No encontramos ese hallazgo.'], 404);
        }
        try {
            $result = $assistant->suggest($model);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['data' => $result + [
            'label' => 'Generado por IA · revisar antes de usar',
            'issue' => $model->issue ? ['number' => $model->issue->number, 'key' => $project->key.'-'.$model->issue->number] : null,
        ]]);
    }
}

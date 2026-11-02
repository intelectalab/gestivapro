<?php

namespace App\Http\Controllers\Api\Projects;

use App\Models\DocPage;
use App\Models\Project;
use App\Models\Threat;
use App\Models\ThreatModel;
use App\Support\Audit\AuditLogger;
use App\Support\Organizations\OrgSettings;
use App\Support\Projects\Activities;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * S13-6 · Modelo de amenazas del proyecto (STRIDE). Lo ven quienes ven la seguridad; lo editan quienes
 * administran la seguridad; lo aprueba quien administra el proyecto (el Líder). Aprobado deja en verde
 * la puerta «Modelo de amenazas aprobado»; si la organización lo exige, sin él no se pasa a Construcción.
 * Cambiar algo después de aprobar lo devuelve a «por aprobar».
 */
class ThreatModelController extends ProjectBaseController
{
    public function show(Project $project, OrgSettings $settings): JsonResponse
    {
        $this->authorizeProject($project, 'sec_view');
        $model = ThreatModel::with(['threats', 'approver:id,name'])->where('project_id', $project->id)->first();
        $user = request()->user();

        return response()->json(['data' => [
            'model' => $model ? [
                'status' => $model->isApproved() ? 'aprobado' : 'borrador',
                'scope' => $model->scope,
                'doc_page' => $model->doc_page_id ? DocPage::where('project_id', $project->id)->whereKey($model->doc_page_id)->first(['id', 'title']) : null,
                'approved_by' => $model->approver?->name,
                'approved_at' => $model->approved_at?->toIso8601String(),
                'threats' => $model->threats->map(fn (Threat $t) => $t->only(['id', 'category', 'threat', 'control', 'residual']))->values(),
            ] : null,
            'required' => (bool) $settings->get('delivery')['require_threat_model'],
            'categories' => ThreatModel::CATEGORIES,
            'residuals' => ThreatModel::RESIDUALS,
            'docs' => DocPage::where('project_id', $project->id)->orderBy('title')->get(['id', 'title']),
            'can' => ['edit' => $this->projects->can($user, $project, 'sec_manage') && ! $project->isArchived(), 'approve' => $this->projects->can($user, $project, 'manage') && ! $project->isArchived()],
        ]]);
    }

    public function update(Request $request, Project $project, AuditLogger $log): JsonResponse
    {
        $this->authorizeChange($project, 'sec_manage');
        $data = $request->validate(['scope' => ['nullable', 'string', 'max:3000'], 'doc_page_id' => ['nullable', 'integer']]);
        $model = $this->model($project);
        $doc = ! empty($data['doc_page_id']) ? DocPage::where('project_id', $project->id)->whereKey($data['doc_page_id'])->value('id') : null;
        $model->fill(['scope' => $data['scope'] ?? null, 'doc_page_id' => $doc])->save();
        $this->changed($model, $project, 'Cambió el alcance del modelo de amenazas', $log);

        return response()->json(['message' => 'Guardado.']);
    }

    public function storeThreat(Request $request, Project $project, AuditLogger $log): JsonResponse
    {
        $this->authorizeChange($project, 'sec_manage');
        $data = $request->validate($this->rules());
        $model = $this->model($project);
        if (Threat::where('model_id', $model->id)->count() >= 200) {
            return response()->json(['message' => 'El modelo llegó a 200 amenazas.'], 422);
        }
        Threat::create($data + ['model_id' => $model->id, 'sort' => (int) Threat::where('model_id', $model->id)->max('sort') + 1]);
        $this->changed($model, $project, 'Agregó una amenaza al modelo: '.$data['threat'], $log);

        return response()->json(['message' => 'Amenaza agregada.'], 201);
    }

    public function updateThreat(Request $request, Project $project, int $threat, AuditLogger $log): JsonResponse
    {
        $this->authorizeChange($project, 'sec_manage');
        $row = $this->threat($project, $threat);
        $row->update($request->validate($this->rules()));
        $this->changed(ThreatModel::find($row->model_id), $project, 'Cambió la amenaza: '.$row->threat, $log);

        return response()->json(['message' => 'Amenaza guardada.']);
    }

    public function destroyThreat(Project $project, int $threat, AuditLogger $log): JsonResponse
    {
        $this->authorizeChange($project, 'sec_manage');
        $row = $this->threat($project, $threat);
        $row->delete();
        $this->changed(ThreatModel::find($row->model_id), $project, 'Quitó la amenaza: '.$row->threat, $log);

        return response()->json(['message' => 'Amenaza quitada.']);
    }

    public function approve(Request $request, Project $project, AuditLogger $log): JsonResponse
    {
        $this->authorizeChange($project, 'manage');
        $model = ThreatModel::where('project_id', $project->id)->first();
        if (! $model || Threat::where('model_id', $model->id)->doesntExist()) {
            return response()->json(['message' => 'Agrega al menos una amenaza antes de aprobar el modelo.'], 422);
        }
        if (Threat::where('model_id', $model->id)->where(fn ($q) => $q->whereNull('control')->orWhere('control', ''))->exists()) {
            return response()->json(['message' => 'Cada amenaza necesita su control antes de aprobar.'], 422);
        }
        $model->forceFill(['status' => 'aprobado', 'approved_by' => $request->user()->id, 'approved_at' => now()])->save();
        $log->record('threat_model.approve', "Aprobó el modelo de amenazas de {$project->key}", $model);
        Activities::log($project, null, 'threat_model.approve', 'Aprobó el modelo de amenazas: la puerta «Modelo de amenazas aprobado» queda en verde');

        return response()->json(['message' => 'Modelo aprobado. La puerta «Modelo de amenazas aprobado» queda en verde.']);
    }

    private function model(Project $project): ThreatModel
    {
        return ThreatModel::firstOrCreate(['project_id' => $project->id], ['status' => 'borrador', 'updated_by' => request()->user()->id]);
    }

    private function threat(Project $project, int $id): Threat
    {
        $modelId = ThreatModel::where('project_id', $project->id)->value('id');
        $row = $modelId ? Threat::where('model_id', $modelId)->find($id) : null;
        if (! $row) {
            abort(response()->json(['message' => 'No encontramos esa amenaza.'], 404));
        }

        return $row;
    }

    private function changed(ThreatModel $model, Project $project, string $summary, AuditLogger $log): void
    {
        $wasApproved = $model->isApproved();
        if ($wasApproved) {
            $model->backToDraft(request()->user());
        } else {
            $model->forceFill(['updated_by' => request()->user()->id])->save();
        }
        $log->record('threat_model.update', $summary.($wasApproved ? ' (el modelo vuelve a «por aprobar»)' : ''), $model);
    }

    /** @return array<string, mixed> */
    private function rules(): array
    {
        return [
            'category' => ['required', Rule::in(array_keys(ThreatModel::CATEGORIES))],
            'threat' => ['required', 'string', 'max:500'],
            'control' => ['nullable', 'string', 'max:1000'],
            'residual' => ['required', Rule::in(array_keys(ThreatModel::RESIDUALS))],
        ];
    }
}

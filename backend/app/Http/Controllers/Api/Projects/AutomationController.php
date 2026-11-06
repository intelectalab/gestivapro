<?php

namespace App\Http\Controllers\Api\Projects;

use App\Models\AutomationRule;
use App\Models\IssueType;
use App\Models\Label;
use App\Models\Project;
use App\Models\ProjectMember;
use App\Models\WorkflowState;
use App\Support\Audit\AuditLogger;
use App\Support\Automation\Automations;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Proyecto · Configuración · Automatización (S7b-1): reglas «cuando → entonces», hasta 20 por proyecto.
 * Las administra quien tiene «Administrar». Las reglas actúan en nombre de quien las creó.
 */
class AutomationController extends ProjectBaseController
{
    public function index(Project $project): JsonResponse
    {
        $this->authorizeProject($project, 'manage');

        return response()->json(['data' => [
            'rules' => AutomationRule::where('project_id', $project->id)->orderBy('id')->get()->map(fn (AutomationRule $r) => $r->only(['id', 'name', 'trigger', 'conditions', 'actions', 'active', 'runs', 'last_error']) + ['last_run_at' => $r->last_run_at?->toIso8601String()])->values(),
            'triggers' => collect(Automations::TRIGGERS)->map(fn ($n, $k) => ['key' => $k, 'name' => $n])->values(),
            'actions' => collect(Automations::ACTIONS)->map(fn ($n, $k) => ['key' => $k, 'name' => $n])->values(),
            'options' => [
                'types' => IssueType::where('active', true)->orderBy('id')->get(['id', 'name']),
                'states' => WorkflowState::where('project_id', $project->id)->orderBy('position')->get(['id', 'name']),
                'labels' => Label::where('project_id', $project->id)->orderBy('name')->get(['id', 'name']),
                'people' => ProjectMember::withoutPlatformAdmins()->with('user:id,name')->where('project_id', $project->id)->get()->map(fn ($m) => ['id' => $m->user_id, 'name' => $m->user?->name])->values(),
                'priorities' => ['critica', 'alta', 'media', 'baja'],
            ],
            'max' => Automations::MAX_RULES,
            'can_edit' => ! $project->isArchived(),
        ]]);
    }

    public function store(Request $request, Project $project, AuditLogger $audit): JsonResponse
    {
        $this->authorizeChange($project, 'manage');
        if (AutomationRule::where('project_id', $project->id)->count() >= Automations::MAX_RULES) {
            return response()->json(['message' => 'Un proyecto puede tener hasta '.Automations::MAX_RULES.' reglas.'], 422);
        }
        $data = $this->validated($request, $project);
        $rule = AutomationRule::create($data + ['project_id' => $project->id, 'created_by' => $request->user()->id]);
        $audit->record('automation.create', "Creó la regla «{$rule->name}» en {$project->key}", $rule);

        return response()->json(['data' => ['id' => $rule->id], 'message' => 'Regla creada.'], 201);
    }

    public function update(Request $request, Project $project, int $rule, AuditLogger $audit): JsonResponse
    {
        $this->authorizeChange($project, 'manage');
        $model = $this->find($project, $rule);
        $data = $request->has('trigger') ? $this->validated($request, $project) : $request->validate(['active' => ['required', 'boolean']]);
        $model->update($data + ($request->has('trigger') ? ['created_by' => $request->user()->id] : []));
        $audit->record('automation.update', ($request->has('trigger') ? 'Cambió' : ($model->active ? 'Activó' : 'Pausó'))." la regla «{$model->name}» en {$project->key}", $model);

        return response()->json(['message' => 'Regla guardada.']);
    }

    public function destroy(Project $project, int $rule, AuditLogger $audit): JsonResponse
    {
        $this->authorizeChange($project, 'manage');
        $model = $this->find($project, $rule);
        $model->delete();
        $audit->record('automation.delete', "Quitó la regla «{$model->name}» de {$project->key}", $model);

        return response()->json(['message' => 'Regla quitada.']);
    }

    private function find(Project $project, int $id): AutomationRule
    {
        $rule = AutomationRule::where('project_id', $project->id)->find($id);
        if (! $rule) {
            abort(response()->json(['message' => 'No encontramos esa regla.'], 404));
        }

        return $rule;
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, Project $project): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'min:3', 'max:120'],
            'trigger' => ['required', Rule::in(array_keys(Automations::TRIGGERS))],
            'conditions' => ['nullable', 'array'],
            'conditions.type_id' => ['nullable', 'integer'],
            'conditions.priority' => ['nullable', Rule::in(['critica', 'alta', 'media', 'baja'])],
            'conditions.status_id' => ['nullable', 'integer'],
            'actions' => ['required', 'array', 'min:1', 'max:5'],
            'actions.*.type' => ['required', Rule::in(array_keys(Automations::ACTIONS))],
            'actions.*.user_id' => ['nullable', 'integer'],
            'actions.*.status_id' => ['nullable', 'integer'],
            'actions.*.label_id' => ['nullable', 'integer'],
            'actions.*.to' => ['nullable', Rule::in(['lead', 'user'])],
            'active' => ['sometimes', 'boolean'],
        ], ['actions.required' => 'Agrega al menos una acción.']);

        $fail = fn (string $m) => abort(response()->json(['message' => $m, 'errors' => ['actions' => [$m]]], 422));
        $states = WorkflowState::where('project_id', $project->id)->pluck('id');
        $members = ProjectMember::where('project_id', $project->id)->pluck('user_id');
        $c = array_filter($data['conditions'] ?? [], fn ($v) => $v !== null && $v !== '');
        if (isset($c['status_id']) && ! $states->contains((int) $c['status_id'])) {
            $fail('Ese estado no es de este proyecto.');
        }
        if (isset($c['type_id']) && ! IssueType::whereKey($c['type_id'])->exists()) {
            $fail('Ese tipo no existe.');
        }
        foreach ($data['actions'] as $a) {
            match ($a['type']) {
                'assign' => $members->contains((int) ($a['user_id'] ?? 0)) || $fail('Asignar: la persona debe ser del equipo del proyecto.'),
                'move' => $states->contains((int) ($a['status_id'] ?? 0)) || $fail('Mover: elige un estado del proyecto.'),
                'label' => Label::where('project_id', $project->id)->whereKey($a['label_id'] ?? 0)->exists() || $fail('Etiqueta: elige una del proyecto.'),
                'notify' => ($a['to'] ?? 'lead') === 'lead' || $members->contains((int) ($a['user_id'] ?? 0)) || $fail('Avisar: la persona debe ser del equipo del proyecto.'),
                'create_issue' => $data['trigger'] === 'finding_critical' || $fail('«Crear incidencia desde el hallazgo» solo sirve cuando llega un hallazgo crítico.'),
                default => true,
            };
            if ($data['trigger'] === 'finding_critical' && in_array($a['type'], ['assign', 'move', 'label', 'close_subtasks'], true)) {
                $fail('Con «Llega un hallazgo crítico» solo se puede crear la incidencia o avisar.');
            }
        }
        $data['conditions'] = $c;
        $data['actions'] = array_map(fn ($a) => array_filter($a, fn ($v) => $v !== null), $data['actions']);

        return $data;
    }
}

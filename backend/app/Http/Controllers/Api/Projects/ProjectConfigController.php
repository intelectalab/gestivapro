<?php

namespace App\Http\Controllers\Api\Projects;

use App\Models\Component;
use App\Models\CustomField;
use App\Models\Issue;
use App\Models\Label;
use App\Models\Project;
use App\Models\Role;
use App\Models\WorkflowState;
use App\Models\WorkflowTransition;
use App\Support\Projects\Activities;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** Configuración del proyecto: flujo de trabajo, etiquetas, componentes y campos personalizados. */
class ProjectConfigController extends ProjectBaseController
{
    /**
     * Guarda el flujo completo (estados y transiciones). Un estado que se quita debe estar vacío o
     * indicar a qué estado pasan sus incidencias.
     */
    public function saveWorkflow(Request $request, Project $project): JsonResponse
    {
        $this->authorizeProject($project, 'manage');
        $roleKeys = Role::where('scope', 'project')->pluck('key')->all();
        $data = $request->validate([
            'states' => ['required', 'array', 'min:2', 'max:12'],
            'states.*.id' => ['nullable', 'integer'],
            'states.*.name' => ['required', 'string', 'max:40', 'distinct'],
            'states.*.category' => ['required', Rule::in(WorkflowState::CATEGORIES)],
            'states.*.wip_limit' => ['nullable', 'integer', 'min:1', 'max:99'],
            'states.*.allowed_role_keys' => ['nullable', 'array'],
            'states.*.allowed_role_keys.*' => [Rule::in($roleKeys)],
            'transitions' => ['present', 'array', 'max:30'],
            'transitions.*.from' => ['nullable', 'string'],
            'transitions.*.to' => ['required', 'string'],
            'transitions.*.rule' => ['required', Rule::in(WorkflowTransition::RULES)],
            'move_to' => ['nullable', 'array'],
        ], ['states.*.name.distinct' => 'Hay dos estados con el mismo nombre.']);

        $categories = array_column($data['states'], 'category');
        if (! in_array('pendiente', $categories, true) || ! in_array('terminado', $categories, true)) {
            return $this->invalid('states', 'El flujo necesita al menos un estado «Pendiente» y uno «Terminado».');
        }

        DB::transaction(function () use ($project, $data): void {
            $existing = WorkflowState::where('project_id', $project->id)->get()->keyBy('id');
            $keep = [];
            $byName = [];

            foreach (array_values($data['states']) as $i => $s) {
                $state = ! empty($s['id']) && $existing->has($s['id']) ? $existing[$s['id']] : new WorkflowState(['project_id' => $project->id]);
                $state->fill(['project_id' => $project->id, 'name' => trim($s['name']), 'category' => $s['category'], 'wip_limit' => $s['wip_limit'] ?? null, 'allowed_role_keys' => $s['allowed_role_keys'] ?: null, 'position' => $i])->save();
                $keep[] = $state->id;
                $byName[$state->name] = $state;
            }

            // Estados quitados: sus incidencias pasan al estado indicado (o al primero).
            foreach ($existing->except($keep) as $removed) {
                $target = $byName[$data['move_to'][$removed->id] ?? ''] ?? reset($byName);
                Issue::withTrashed()->where('status_id', $removed->id)->update(['status_id' => $target->id]);
                $removed->delete();
            }

            WorkflowTransition::where('project_id', $project->id)->delete();
            foreach ($data['transitions'] as $t) {
                if (isset($byName[$t['to']]) && ($t['from'] === null || $t['from'] === '' || isset($byName[$t['from']]))) {
                    WorkflowTransition::create(['project_id' => $project->id, 'from_state_id' => $t['from'] ? $byName[$t['from']]->id : null, 'to_state_id' => $byName[$t['to']]->id, 'rule' => $t['rule']]);
                }
            }
        });
        Activities::log($project, null, 'project.workflow', 'Cambió el flujo de trabajo');

        return response()->json(['message' => 'Flujo guardado.']);
    }

    public function storeLabel(Request $request, Project $project): JsonResponse
    {
        $this->authorizeProject($project, 'manage');
        $data = $request->validate(['name' => ['required', 'string', 'max:40'], 'color' => ['required', 'regex:/^#[0-9a-fA-F]{6}$/']]);
        if (Label::where('project_id', $project->id)->where('name', trim($data['name']))->exists()) {
            return $this->invalid('name', 'Ya existe una etiqueta con ese nombre.');
        }
        Label::create(['project_id' => $project->id, 'name' => trim($data['name']), 'color' => $data['color']]);

        return response()->json(['message' => 'Etiqueta creada.'], 201);
    }

    public function destroyLabel(Project $project, int $label): JsonResponse
    {
        $this->authorizeProject($project, 'manage');
        Label::where('project_id', $project->id)->findOrFail($label)->delete();

        return response()->json(['message' => 'Etiqueta eliminada.']);
    }

    public function storeComponent(Request $request, Project $project): JsonResponse
    {
        $this->authorizeProject($project, 'manage');
        $data = $request->validate(['name' => ['required', 'string', 'max:80'], 'description' => ['nullable', 'string', 'max:255']]);
        Component::create(['project_id' => $project->id] + $data);

        return response()->json(['message' => 'Componente creado.'], 201);
    }

    public function destroyComponent(Project $project, int $component): JsonResponse
    {
        $this->authorizeProject($project, 'manage');
        Component::where('project_id', $project->id)->findOrFail($component)->delete();

        return response()->json(['message' => 'Componente eliminado.']);
    }

    public function storeField(Request $request, Project $project): JsonResponse
    {
        $this->authorizeProject($project, 'manage');
        $data = $this->validateField($request);
        CustomField::create(['project_id' => $project->id, 'position' => (int) CustomField::where('project_id', $project->id)->max('position') + 1] + $data);

        return response()->json(['message' => 'Campo creado.'], 201);
    }

    public function updateField(Request $request, Project $project, int $field): JsonResponse
    {
        $this->authorizeProject($project, 'manage');
        $model = CustomField::where('project_id', $project->id)->findOrFail($field);
        $data = $this->validateField($request);
        if ($data['type'] !== $model->type) {
            return $this->invalid('type', 'El tipo de un campo no se cambia: crea un campo nuevo.');
        }
        $model->update($data);

        return response()->json(['message' => 'Campo guardado.']);
    }

    public function destroyField(Project $project, int $field): JsonResponse
    {
        $this->authorizeProject($project, 'manage');
        CustomField::where('project_id', $project->id)->findOrFail($field)->delete();

        return response()->json(['message' => 'Campo eliminado. Los valores ya cargados se dejan de mostrar.']);
    }

    /** @return array<string, mixed> */
    private function validateField(Request $request): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:60'],
            'type' => ['required', Rule::in(CustomField::TYPES)],
            'options' => ['required_if:type,list', 'nullable', 'array', 'max:30'],
            'options.*' => ['string', 'max:60', 'distinct'],
            'issue_type_keys' => ['nullable', 'array'],
            'issue_type_keys.*' => ['string', 'max:30'],
            'required' => ['boolean'],
        ], ['options.required_if' => 'Una lista necesita opciones.']);
        $data['options'] = $data['type'] === 'list' ? array_values(array_filter(array_map('trim', $data['options'] ?? []))) : null;
        $data['issue_type_keys'] = $data['issue_type_keys'] ?: null;

        return $data;
    }

    private function invalid(string $field, string $message): JsonResponse
    {
        return response()->json(['message' => $message, 'errors' => [$field => [$message]]], 422);
    }
}

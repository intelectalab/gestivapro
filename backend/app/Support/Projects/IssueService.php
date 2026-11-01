<?php

namespace App\Support\Projects;

use App\Models\Component;
use App\Models\CustomField;
use App\Models\Issue;
use App\Models\IssueType;
use App\Models\Label;
use App\Models\Project;
use App\Models\ProjectMember;
use App\Models\Role;
use App\Models\Sprint;
use App\Models\User;
use App\Models\WorkflowState;
use App\Models\WorkflowTransition;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Crear y cambiar incidencias respetando las reglas del proyecto: todo lo relacionado (tipo, estado,
 * sprint, responsable, etiquetas…) debe ser del mismo proyecto, y los cambios de estado cumplen
 * «quién puede mover», el límite de la columna, «requiere aprobación» y «criterios cumplidos».
 */
class IssueService
{
    private const LABELS = ['title' => 'el título', 'priority' => 'la prioridad', 'assignee_id' => 'el responsable', 'sprint_id' => 'el sprint', 'points' => 'los puntos', 'due_on' => 'el vencimiento', 'type_id' => 'el tipo', 'component_id' => 'el componente', 'description' => 'la descripción', 'acceptance_criteria' => 'los criterios'];

    public function __construct(private readonly ProjectAccess $access) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function create(Project $project, array $data, User $actor, bool $log = true): Issue
    {
        return DB::transaction(function () use ($project, $data, $actor, $log): Issue {
            $data = $this->checkRelations($project, $data, null);
            $first = WorkflowState::where('project_id', $project->id)->orderBy('position')->firstOrFail();

            // Número correlativo del proyecto, sin huecos ni repeticiones aunque dos personas creen a la vez.
            $number = (int) DB::selectOne('UPDATE projects SET issue_seq = issue_seq + 1 WHERE id = ? RETURNING issue_seq', [$project->id])->issue_seq;
            $rank = (float) (Issue::where('project_id', $project->id)->max('rank') ?? 0) + 1000;

            $issue = new Issue(Arr::only($data, ['type_id', 'title', 'description', 'acceptance_criteria', 'priority', 'assignee_id', 'sprint_id', 'parent_id', 'component_id', 'points', 'due_on']));
            $issue->forceFill([
                'project_id' => $project->id,
                'number' => $number,
                'status_id' => $first->id,
                'reporter_id' => $actor->id,
                'rank' => $rank,
                'custom_values' => $this->customValues($project, (int) $data['type_id'], $data['custom_values'] ?? [], [], true),
            ])->save();

            if (array_key_exists('label_ids', $data)) {
                $this->syncLabels($issue, $data['label_ids']);
            }
            $issue->setRelation('project', $project);
            if ($log) {
                Activities::log($project, $issue, 'issue.create', "Creó {$issue->key()} · {$issue->title}");
            }

            return $issue;
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(Issue $issue, array $data, User $actor): Issue
    {
        $project = $issue->project;

        return DB::transaction(function () use ($issue, $data, $actor, $project): Issue {
            $data = $this->checkRelations($project, $data, $issue);
            $changes = [];

            foreach (['type_id', 'title', 'description', 'acceptance_criteria', 'priority', 'assignee_id', 'sprint_id', 'parent_id', 'component_id', 'points', 'due_on', 'rank'] as $field) {
                if (array_key_exists($field, $data)) {
                    $issue->{$field} = $data[$field];
                }
            }
            foreach (array_keys(array_intersect_key($issue->getDirty(), self::LABELS)) as $field) {
                $changes[] = self::LABELS[$field];
            }

            if (array_key_exists('custom_values', $data) || $issue->isDirty('type_id')) {
                $issue->custom_values = $this->customValues($project, (int) $issue->type_id, $data['custom_values'] ?? [], $issue->custom_values ?? [], array_key_exists('custom_values', $data));
                if ($issue->isDirty('custom_values')) {
                    $changes[] = 'los campos';
                }
            }

            if (array_key_exists('status_id', $data) && (int) $data['status_id'] !== $issue->status_id) {
                $this->transition($issue, WorkflowState::where('project_id', $project->id)->findOrFail($data['status_id']), $actor);
            }

            $issue->save();
            if (array_key_exists('label_ids', $data)) {
                $this->syncLabels($issue, $data['label_ids']);
                $changes[] = 'las etiquetas';
            }

            if ($changes) {
                Activities::log($project, $issue, 'issue.update', 'Cambió '.implode(', ', array_unique($changes))." de {$issue->key()}");
            }

            return $issue;
        });
    }

    /** Cambia el estado si se cumplen las reglas del flujo; si no, explica por qué. */
    private function transition(Issue $issue, WorkflowState $to, User $actor): void
    {
        $project = $issue->project;
        $perms = $this->access->permissions($actor, $project);
        $roleKey = $this->access->roleKey($actor, $project);
        $isAdmin = in_array('manage', $perms, true) && $roleKey === null;

        if (! empty($to->allowed_role_keys) && ! $isAdmin && ! in_array($roleKey, $to->allowed_role_keys, true)) {
            $this->fail('status_id', "Solo pueden mover a «{$to->name}»: ".$this->roleNames($to->allowed_role_keys).'.');
        }

        if ($to->wip_limit) {
            $count = Issue::where('status_id', $to->id)->where('id', '!=', $issue->id)
                ->when($project->usesSprints() && $issue->sprint_id, fn ($q) => $q->where('sprint_id', $issue->sprint_id))
                ->count();
            if ($count >= $to->wip_limit) {
                $this->fail('status_id', "«{$to->name}» ya tiene {$count} incidencias y su límite es {$to->wip_limit}. Termina alguna antes de mover otra.");
            }
        }

        $rules = WorkflowTransition::where('to_state_id', $to->id)
            ->where(fn ($q) => $q->whereNull('from_state_id')->orWhere('from_state_id', $issue->status_id))
            ->pluck('rule')->all();
        if ($to->category === 'terminado' && $project->require_acceptance) {
            $rules[] = 'criteria';
        }

        if (in_array('criteria', $rules, true) && ! $issue->criteriaMet()) {
            $this->fail('status_id', 'Marca todos los criterios de aceptación antes de pasarla a «'.$to->name.'».');
        }
        if (in_array('approval', $rules, true)) {
            if (! in_array('approve', $perms, true)) {
                $this->fail('status_id', "Pasar a «{$to->name}» requiere aprobación: solo puede hacerlo quien tiene el permiso «Aprobar».");
            }
            $issue->forceFill(['approved_by' => $actor->id, 'approved_at' => now()]);
        }

        $from = $issue->status?->name;
        $issue->status_id = $to->id;
        $issue->resolved_at = $to->category === 'terminado' ? now() : null;
        Activities::log($project, $issue, 'issue.move', "Movió {$issue->key()} de «{$from}» a «{$to->name}»", ['from' => $from, 'to' => $to->name]);
    }

    /**
     * Todo lo que se relaciona con la incidencia debe ser del mismo proyecto (y de la organización).
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function checkRelations(Project $project, array $data, ?Issue $issue): array
    {
        if (isset($data['type_id']) && ! IssueType::where('active', true)->whereKey($data['type_id'])->exists()) {
            $this->fail('type_id', 'Ese tipo de incidencia no existe o está desactivado.');
        }
        if (! empty($data['assignee_id']) && ! ProjectMember::where('project_id', $project->id)->where('user_id', $data['assignee_id'])->exists()) {
            $this->fail('assignee_id', 'El responsable debe ser integrante del proyecto.');
        }
        if (! empty($data['sprint_id'])) {
            if (! $project->usesSprints()) {
                $this->fail('sprint_id', 'Este proyecto no usa sprints.');
            }
            if (! Sprint::where('project_id', $project->id)->where('status', '!=', 'cerrado')->whereKey($data['sprint_id'])->exists()) {
                $this->fail('sprint_id', 'Ese sprint no existe o ya se cerró.');
            }
        }
        if (! empty($data['parent_id'])) {
            if ($issue && (int) $data['parent_id'] === $issue->id) {
                $this->fail('parent_id', 'Una incidencia no puede ser su propia subtarea.');
            }
            if (! Issue::where('project_id', $project->id)->whereNull('parent_id')->whereKey($data['parent_id'])->exists()) {
                $this->fail('parent_id', 'La incidencia principal debe ser del mismo proyecto.');
            }
        }
        if (! empty($data['component_id']) && ! Component::where('project_id', $project->id)->whereKey($data['component_id'])->exists()) {
            $this->fail('component_id', 'Ese componente no es de este proyecto.');
        }
        if (isset($data['label_ids'])) {
            $valid = Label::where('project_id', $project->id)->whereIn('id', $data['label_ids'])->pluck('id')->all();
            if (count($valid) !== count(array_unique($data['label_ids']))) {
                $this->fail('label_ids', 'Alguna etiqueta no es de este proyecto.');
            }
        }
        if (array_key_exists('acceptance_criteria', $data)) {
            $data['acceptance_criteria'] = array_values(array_map(fn (array $c) => ['text' => trim((string) $c['text']), 'done' => (bool) ($c['done'] ?? false)], array_filter($data['acceptance_criteria'] ?? [], fn ($c) => trim((string) ($c['text'] ?? '')) !== '')));
        }

        return $data;
    }

    /**
     * Valida los campos personalizados según su tipo; los obligatorios del tipo de incidencia deben venir.
     *
     * @param  array<string|int, mixed>  $incoming
     * @param  array<string|int, mixed>  $current
     * @return array<string, mixed>
     */
    private function customValues(Project $project, int $typeId, array $incoming, array $current, bool $checkRequired): array
    {
        $typeKey = IssueType::find($typeId)?->key;
        $fields = CustomField::where('project_id', $project->id)->get();
        $values = [];

        foreach ($fields as $field) {
            $applies = empty($field->issue_type_keys) || in_array($typeKey, $field->issue_type_keys, true);
            if (! $applies) {
                continue;
            }
            $id = (string) $field->id;
            $value = array_key_exists($id, $incoming) ? $incoming[$id] : ($current[$id] ?? null);

            if ($value === null || $value === '') {
                if ($checkRequired && $field->required) {
                    $this->fail("custom_values.$id", "Falta «{$field->name}».");
                }

                continue;
            }

            $values[$id] = match ($field->type) {
                'number' => is_numeric($value) ? $value + 0 : $this->fail("custom_values.$id", "«{$field->name}» debe ser un número."),
                'date' => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $value) === 1 ? $value : $this->fail("custom_values.$id", "«{$field->name}» debe ser una fecha."),
                'list' => in_array($value, $field->options ?? [], true) ? $value : $this->fail("custom_values.$id", "«{$field->name}» no tiene esa opción."),
                'checkbox' => (bool) $value,
                default => mb_substr(trim((string) $value), 0, 500),
            };
        }

        return $values;
    }

    /** @param  list<int>  $labelIds */
    private function syncLabels(Issue $issue, array $labelIds): void
    {
        DB::table('issue_labels')->where('issue_id', $issue->id)->delete();
        foreach (array_unique($labelIds) as $labelId) {
            DB::table('issue_labels')->insert(['org_id' => $issue->org_id, 'issue_id' => $issue->id, 'label_id' => $labelId]);
        }
    }

    /** @param  list<string>  $keys */
    private function roleNames(array $keys): string
    {
        return Role::where('scope', 'project')->whereIn('key', $keys)->pluck('name')->implode(', ');
    }

    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }
}

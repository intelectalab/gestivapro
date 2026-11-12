<?php

namespace App\Support\Projects;

use App\Models\Component;
use App\Models\CustomField;
use App\Models\Environment;
use App\Models\IssueType;
use App\Models\Label;
use App\Models\Project;
use App\Models\ProjectMember;
use App\Models\ProjectTemplate;
use App\Models\Role;
use App\Models\Sprint;
use App\Models\User;
use App\Models\WorkflowState;
use App\Models\WorkflowTransition;
use App\Support\Billing\PlanLimits;
use App\Support\Lifecycle\Lifecycle;
use Illuminate\Support\Facades\DB;

/**
 * Crea proyectos desde una plantilla (del sistema o propia) y guarda un proyecto como plantilla.
 * Una plantilla lleva: metodología, duración del sprint, estados, transiciones (por nombre de
 * estado), etiquetas, componentes, campos y, opcionalmente, incidencias.
 * Todo proyecto nace con sus entornos (Desarrollo, Staging, Producción) y las fases de su ciclo de vida.
 */
class ProjectFactory
{
    public function __construct(private readonly IssueService $issues, private readonly Lifecycle $lifecycle) {}

    /**
     * @param  array<string, mixed>  $data  datos del proyecto (key, name, lifecycle, visibility…)
     * @param  array<string, mixed>  $template
     * @param  list<array<string, mixed>>|null  $templateIssues
     */
    public function create(array $data, array $template, User $creator, ?array $templateIssues = null): Project
    {
        app(PlanLimits::class)->assertCanAdd('projects');

        return DB::transaction(function () use ($data, $template, $creator, $templateIssues): Project {
            $project = Project::create($data + [
                'methodology' => $template['methodology'] ?? 'scrum',
                'sprint_days' => $template['sprint_days'] ?? 14,
                'lead_id' => $creator->id,
                'created_by' => $creator->id,
            ]);

            $states = [];
            foreach (array_values($template['states'] ?? []) as $i => $s) {
                $states[$s['name']] = WorkflowState::create([
                    'project_id' => $project->id,
                    'name' => $s['name'],
                    'category' => $s['category'] ?? 'en_curso',
                    'wip_limit' => $s['wip_limit'] ?? null,
                    'allowed_role_keys' => $s['allowed_role_keys'] ?? null,
                    'position' => $i,
                ]);
            }
            foreach ($template['transitions'] ?? [] as $t) {
                if (isset($states[$t['to']]) && ($t['from'] === null || isset($states[$t['from']]))) {
                    WorkflowTransition::create(['project_id' => $project->id, 'from_state_id' => $t['from'] ? $states[$t['from']]->id : null, 'to_state_id' => $states[$t['to']]->id, 'rule' => $t['rule']]);
                }
            }
            foreach ($template['labels'] ?? [] as $l) {
                Label::create(['project_id' => $project->id, 'name' => $l['name'], 'color' => $l['color'] ?? '#2F80D1']);
            }
            // S31-4 (QA-04): los defectos que escaparon a Producción se marcan con esta etiqueta.
            Label::firstOrCreate(['project_id' => $project->id, 'name' => 'defecto-produccion'], ['color' => '#B42318']);
            foreach ($template['components'] ?? [] as $c) {
                Component::create(['project_id' => $project->id, 'name' => $c['name'], 'description' => $c['description'] ?? null]);
            }
            foreach (array_values($template['fields'] ?? []) as $i => $f) {
                CustomField::create(['project_id' => $project->id, 'name' => $f['name'], 'type' => $f['type'], 'options' => $f['options'] ?? null, 'issue_type_keys' => $f['issue_type_keys'] ?? null, 'required' => $f['required'] ?? false, 'position' => $i]);
            }

            $leadRole = Role::where('scope', 'project')->where('key', 'lider')->firstOrFail();
            ProjectMember::create(['project_id' => $project->id, 'user_id' => $creator->id, 'role_id' => $leadRole->id, 'added_by' => $creator->id]);

            if ($project->usesSprints()) {
                Sprint::create(['project_id' => $project->id, 'name' => 'Sprint 1', 'status' => 'planificado']);
            }

            $types = IssueType::pluck('id', 'key');
            foreach ($templateIssues ?? [] as $i) {
                $this->issues->create($project, [
                    'type_id' => $types[$i['type_key'] ?? 'tarea'] ?? $types->first(),
                    'title' => $i['title'],
                    'description' => $i['description'] ?? null,
                    'acceptance_criteria' => array_map(fn ($c) => ['text' => $c['text'], 'done' => false], $i['acceptance_criteria'] ?? []),
                    'priority' => $i['priority'] ?? 'media',
                    'points' => $i['points'] ?? null,
                ], $creator, false);
            }

            $this->setUpDelivery($project);
            Activities::log($project, null, 'project.create', 'Creó el proyecto');

            return $project;
        });
    }

    /** Entornos de fábrica y fases del ciclo de vida, si el proyecto todavía no los tiene. */
    public function setUpDelivery(Project $project): void
    {
        if (! Environment::where('project_id', $project->id)->exists()) {
            foreach (config('lifecycle.environments') as $i => $env) {
                $model = new Environment(['project_id' => $project->id, 'name' => $env['name'], 'kind' => $env['kind'], 'position' => $i]);
                $model->org_id = $project->org_id;
                $model->save();
            }
        }
        if (! $project->phases()->exists()) {
            $this->lifecycle->initialize($project);
        }
    }

    /** Configuración del proyecto con la forma de una plantilla. */
    public function snapshot(Project $project, bool $withIssues): array
    {
        $project->load(['states', 'transitions', 'labels', 'components', 'fields']);
        $names = $project->states->pluck('name', 'id');

        $config = [
            'methodology' => $project->methodology,
            'sprint_days' => $project->sprint_days,
            'states' => $project->states->map(fn (WorkflowState $s) => array_filter(['name' => $s->name, 'category' => $s->category, 'wip_limit' => $s->wip_limit, 'allowed_role_keys' => $s->allowed_role_keys], fn ($v) => $v !== null))->values()->all(),
            'transitions' => $project->transitions->map(fn (WorkflowTransition $t) => ['from' => $t->from_state_id ? $names[$t->from_state_id] : null, 'to' => $names[$t->to_state_id], 'rule' => $t->rule])->values()->all(),
            'labels' => $project->labels->map(fn (Label $l) => ['name' => $l->name, 'color' => $l->color])->values()->all(),
            'components' => $project->components->map(fn (Component $c) => ['name' => $c->name, 'description' => $c->description])->values()->all(),
            'fields' => $project->fields->map(fn (CustomField $f) => ['name' => $f->name, 'type' => $f->type, 'options' => $f->options, 'issue_type_keys' => $f->issue_type_keys, 'required' => $f->required])->values()->all(),
        ];

        $issues = null;
        if ($withIssues) {
            $issues = $project->issues()->with('type')->whereNull('parent_id')->orderBy('number')->limit(500)->get()
                ->map(fn ($i) => ['type_key' => $i->type->key, 'title' => $i->title, 'description' => $i->description, 'priority' => $i->priority, 'points' => $i->points, 'acceptance_criteria' => array_map(fn ($c) => ['text' => $c['text']], $i->acceptance_criteria ?? [])])
                ->all();
        }

        return [$config, $issues];
    }

    /**
     * La plantilla elegida al crear: «scrum», «kanban», «cascada» o «propia:ID».
     *
     * @return array{0: array<string, mixed>, 1: list<array<string, mixed>>|null}|null
     */
    public function resolveTemplate(string $choice): ?array
    {
        if ($system = config("projects.templates.$choice")) {
            return [$system, null];
        }
        if (preg_match('/^propia:(\d+)$/', $choice, $m) === 1 && $tpl = ProjectTemplate::find((int) $m[1])) {
            return [$tpl->config, $tpl->issues];
        }

        return null;
    }
}

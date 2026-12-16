<?php

namespace App\Http\Controllers\Api\Projects;

use App\Models\Finding;
use App\Models\Issue;
use App\Models\IssueType;
use App\Models\Membership;
use App\Models\Project;
use App\Models\ProjectTemplate;
use App\Models\ScanJob;
use App\Models\Sprint;
use App\Models\User;
use App\Support\Audit\AuditLogger;
use App\Support\Auth\Access;
use App\Support\Delivery\Standard;
use App\Support\Projects\Activities;
use App\Support\Projects\ProjectFactory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

/** Proyectos: lista, crear desde plantilla, ficha y resumen, datos generales, plantillas propias y papelera. */
class ProjectController extends ProjectBaseController
{
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $projects = $this->projects->visibleQuery($user)->with('lead:id,name')->orderByRaw('lower(name)')->get();

        $stats = Issue::whereIn('issues.project_id', $projects->pluck('id'))->whereNull('issues.parent_id')
            ->join('workflow_states', 'workflow_states.id', '=', 'issues.status_id')
            ->selectRaw("issues.project_id, count(*) as total, sum(case when workflow_states.category = 'terminado' then 1 else 0 end) as done")
            ->groupBy('issues.project_id')->get()->keyBy('project_id');

        return response()->json(['data' => $projects->map(fn (Project $p) => [
            'key' => $p->key,
            'name' => $p->name,
            'methodology' => $p->methodology,
            'status' => $p->status,
            'visibility' => $p->visibility,
            'lead' => $p->lead?->name,
            'progress' => ($t = (int) ($stats[$p->id]->total ?? 0)) ? (int) round(100 * (int) $stats[$p->id]->done / $t) : 0,
        ])->values()]);
    }

    public function store(Request $request, ProjectFactory $factory, Access $access, AuditLogger $audit): JsonResponse
    {
        if (! $access->can($request->user(), 'projects_create')) {
            return response()->json(['message' => 'No tienes permiso para crear proyectos.'], 403);
        }

        $data = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:150'],
            'key' => ['required', 'string', 'regex:/^[A-Z]{2,10}$/'],
            'template' => ['required', 'string', 'max:30'],
            'lifecycle' => ['required', Rule::in(Project::LIFECYCLES)],
            'visibility' => ['required', Rule::in(Project::VISIBILITIES)],
            'category' => ['nullable', Rule::in(Project::CATEGORIES)],
            'client_name' => ['nullable', 'string', 'max:150'],
            'apply_delivery_standard' => ['boolean'],
        ], ['key.regex' => 'La clave debe tener de 2 a 10 letras mayúsculas, sin espacios ni números (por ejemplo PCL).']);

        if (Project::withTrashed()->where('key', $data['key'])->exists()) {
            return response()->json(['message' => 'Esa clave ya está en uso.', 'errors' => ['key' => ['Esa clave ya está en uso en tu organización.']]], 422);
        }
        $template = $factory->resolveTemplate($data['template']);
        if (! $template) {
            return response()->json(['message' => 'Esa plantilla no existe.', 'errors' => ['template' => ['Esa plantilla no existe.']]], 422);
        }

        $project = $factory->create([
            'name' => $data['name'],
            'key' => $data['key'],
            'lifecycle' => $data['lifecycle'],
            'visibility' => $data['visibility'],
            'category' => $data['category'] ?? 'cliente',
            'client_name' => $data['client_name'] ?? null,
            'apply_delivery_standard' => $data['apply_delivery_standard'] ?? true,
        ], $template[0], $request->user(), $template[1]);
        $audit->record('project.create', "Creó el proyecto {$project->key} · {$project->name}", $project);

        return response()->json(['data' => ['key' => $project->key], 'message' => 'Proyecto creado.'], 201);
    }

    /** Ficha del proyecto: datos, configuración, resumen y mis permisos. */
    public function show(Request $request, Project $project): JsonResponse
    {
        $this->authorizeProject($project);
        $project->load(['lead:id,name', 'states', 'transitions', 'labels', 'components', 'fields']);
        $user = $request->user();

        $issues = Issue::where('project_id', $project->id)->whereNull('parent_id')->with('status:id,category')->get(['id', 'status_id', 'due_on', 'sprint_id', 'points']);
        $done = $issues->filter(fn ($i) => $i->status->category === 'terminado');
        $active = Sprint::where('project_id', $project->id)->where('status', 'activo')->first();
        $sprintIssues = $active ? $issues->where('sprint_id', $active->id) : collect();

        return response()->json(['data' => [
            'key' => $project->key,
            'name' => $project->name,
            'description' => $project->description,
            'methodology' => $project->methodology,
            'lifecycle' => $project->lifecycle,
            'sprint_days' => $project->sprint_days,
            'visibility' => $project->visibility,
            'status' => $project->status,
            'category' => $project->category,
            'client_name' => $project->client_name,
            'require_acceptance' => $project->require_acceptance,
            'apply_delivery_standard' => $project->apply_delivery_standard,
            'block_closing_blocked' => $project->block_closing_blocked,
            'lead' => $project->lead?->only(['id', 'name']),
            'permissions' => $this->projects->permissions($user, $project),
            'my_role' => $this->projects->member($user, $project)?->role?->name,
            'states' => $project->states->map->only(['id', 'name', 'category', 'wip_limit', 'allowed_role_keys', 'position'])->values(),
            'transitions' => $project->transitions->map->only(['id', 'from_state_id', 'to_state_id', 'rule'])->values(),
            'labels' => $project->labels->map->only(['id', 'name', 'color'])->values(),
            'components' => $project->components->map->only(['id', 'name', 'description'])->values(),
            'fields' => $project->fields->map->only(['id', 'name', 'type', 'options', 'issue_type_keys', 'required', 'position'])->values(),
            'types' => IssueType::where('active', true)->orderBy('position')->get(['id', 'key', 'name', 'color']),
            'summary' => [
                'total' => $issues->count(),
                'done' => $done->count(),
                'progress' => $issues->count() ? (int) round(100 * $done->count() / $issues->count()) : 0,
                'in_progress' => $issues->filter(fn ($i) => $i->status->category === 'en_curso')->count(),
                'open' => $issues->count() - $done->count(),
                'overdue' => $issues->filter(fn ($i) => $i->status->category !== 'terminado' && $i->due_on && $i->due_on->isPast() && ! $i->due_on->isToday())->count(),
                'sprint' => $active ? [
                    'id' => $active->id,
                    'name' => $active->name,
                    'goal' => $active->goal,
                    'issues' => $sprintIssues->count(),
                    'issues_done' => $sprintIssues->filter(fn ($i) => $i->status->category === 'terminado')->count(),
                    'points' => (int) $sprintIssues->sum('points'),
                    'points_done' => (int) $sprintIssues->filter(fn ($i) => $i->status->category === 'terminado')->sum('points'),
                    'days_total' => $active->starts_on && $active->ends_on ? $active->starts_on->diffInDays($active->ends_on) + 1 : null,
                    'days_elapsed' => $active->starts_on ? (int) min(max($active->starts_on->diffInDays(now()) + 1, 0), $active->starts_on->diffInDays($active->ends_on ?? now()) + 1) : null,
                ] : null,
            ],
        ]]);
    }

    /**
     * Rediseño «sello» (16/12/2026): datos de la cabecera de todas las pantallas del proyecto. El sello del Estándar
     * y las cifras de hallazgos solo van para quien puede ver la seguridad del proyecto; los demás reciben nulos.
     */
    public function header(Request $request, Project $project, Standard $standard): JsonResponse
    {
        $this->authorizeProject($project);
        if (! $this->projects->can($request->user(), $project, 'sec_view')) {
            return response()->json(['data' => ['standard' => null, 'findings' => null]]);
        }

        $open = Finding::where('project_id', $project->id)->whereIn('status', Finding::OPEN)->get(['priority', 'status', 'due_on']);
        $evaluation = $project->apply_delivery_standard ? $standard->evaluate($project) : null;
        $lastScan = ScanJob::where('project_id', $project->id)->where('status', 'terminado')->max('finished_at');

        return response()->json(['data' => [
            'standard' => $evaluation ? [
                'light' => $evaluation['light'],
                'pass_count' => $evaluation['pass_count'],
                'fail_count' => collect($evaluation['items'])->where('result', 'falla')->count(),
                'missing_count' => collect($evaluation['items'])->whereIn('result', ['pendiente', 'sin_evidencia'])->count(),
                'total' => $evaluation['total'],
                'blocking_count' => $evaluation['blocking_count'],
                'allows_production' => $standard->allowsProduction($evaluation),
                'version' => $evaluation['version']['name'] ?? null,
            ] : null,
            'findings' => [
                'open' => $open->where('status', '!=', 'corregido')->count(),
                'critical' => $open->where('status', '!=', 'corregido')->where('priority', 'critica')->count(),
                'high' => $open->where('status', '!=', 'corregido')->where('priority', 'alta')->count(),
                'to_verify' => $open->where('status', 'corregido')->count(),
                'overdue' => $open->where('status', '!=', 'corregido')->filter(fn (Finding $f) => $f->due_on && $f->due_on->isPast() && ! $f->due_on->isToday())->count(),
                'last_scan_at' => $lastScan ? Carbon::parse($lastScan)->toIso8601String() : null,
            ],
        ]]);
    }

    /** Configuración del proyecto · General. */
    public function update(Request $request, Project $project, AuditLogger $audit): JsonResponse
    {
        // Un proyecto archivado solo se puede reactivar (cambiar su estado).
        $this->authorizeProject($project, 'manage');
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'min:2', 'max:150'],
            'description' => ['nullable', 'string', 'max:5000'],
            'methodology' => ['sometimes', Rule::in(Project::METHODOLOGIES)],
            'lifecycle' => ['sometimes', Rule::in(Project::LIFECYCLES)],
            'sprint_days' => ['sometimes', 'integer', Rule::in([1, 7, 14, 21, 28])],
            'visibility' => ['sometimes', Rule::in(Project::VISIBILITIES)],
            'status' => ['sometimes', Rule::in(Project::STATUSES)],
            'category' => ['sometimes', Rule::in(Project::CATEGORIES)],
            'client_name' => ['nullable', 'string', 'max:150'],
            'require_acceptance' => ['sometimes', 'boolean'],
            'block_closing_blocked' => ['sometimes', 'boolean'],
            'lead_id' => ['sometimes', 'nullable', 'integer'],
        ]);
        if ($project->isArchived() && array_diff(array_keys($data), ['status'])) {
            return response()->json(['message' => 'El proyecto está archivado. Primero cámbiale el estado.'], 422);
        }
        if (! empty($data['lead_id']) && ! $project->members()->where('user_id', $data['lead_id'])->exists()) {
            return response()->json(['message' => 'El líder debe ser integrante del proyecto.', 'errors' => ['lead_id' => ['El líder debe ser integrante del proyecto.']]], 422);
        }

        $before = $project->only(array_keys($data));
        $project->update($data);
        if ($project->wasChanged()) {
            Activities::log($project, null, 'project.update', 'Cambió los datos del proyecto');
            $audit->record('project.update', "Cambió el proyecto {$project->key}", $project, $before, $project->only(array_keys($data)));
        }
        if ($project->usesSprints() && ! Sprint::where('project_id', $project->id)->exists()) {
            Sprint::create(['project_id' => $project->id, 'name' => 'Sprint 1', 'status' => 'planificado']);
        }

        return response()->json(['message' => 'Proyecto guardado.']);
    }

    /** Enviar a la papelera (no se borra nada). */
    public function destroy(Project $project, AuditLogger $audit): JsonResponse
    {
        $this->authorizeProject($project, 'manage');
        $project->delete();
        $audit->record('project.trash', "Envió a la papelera el proyecto {$project->key}", $project);

        return response()->json(['message' => 'Proyecto enviado a la papelera.']);
    }

    public function templates(): JsonResponse
    {
        $system = collect(config('projects.templates'))->map(fn ($t, $k) => ['id' => $k, 'name' => $t['name'], 'description' => $t['description'], 'system' => true])->values();
        $own = ProjectTemplate::with('creator:id,name')->orderBy('name')->get()->map(fn (ProjectTemplate $t) => [
            'id' => 'propia:'.$t->id,
            'template_id' => $t->id,
            'name' => $t->name,
            'description' => $t->description,
            'system' => false,
            'created_by' => $t->creator?->name,
            'created_at' => $t->created_at?->toIso8601String(),
            'issues' => count($t->issues ?? []),
        ]);

        return response()->json(['data' => ['system' => $system, 'own' => $own]]);
    }

    public function storeTemplate(Request $request, Project $project, ProjectFactory $factory, AuditLogger $audit): JsonResponse
    {
        $this->authorizeProject($project, 'manage');
        $data = $request->validate(['name' => ['required', 'string', 'min:2', 'max:120'], 'description' => ['nullable', 'string', 'max:255'], 'include_issues' => ['boolean']]);

        [$config, $issues] = $factory->snapshot($project, (bool) ($data['include_issues'] ?? false));
        $template = ProjectTemplate::create(['name' => $data['name'], 'description' => $data['description'] ?? null, 'config' => $config, 'issues' => $issues, 'created_by' => $request->user()->id]);
        $audit->record('template.create', "Guardó la plantilla {$template->name} desde {$project->key}", $template);

        return response()->json(['message' => 'Plantilla guardada.'], 201);
    }

    public function destroyTemplate(Request $request, ProjectTemplate $template, Access $access, AuditLogger $audit): JsonResponse
    {
        if ($template->created_by !== $request->user()->id && ! $access->isOrgAdmin($request->user())) {
            return response()->json(['message' => 'Solo quien la creó o un administrador puede eliminarla.'], 403);
        }
        $template->delete();
        $audit->record('template.delete', "Eliminó la plantilla {$template->name}", $template);

        return response()->json(['message' => 'Plantilla eliminada.']);
    }

    /** Personas de la organización (para invitar al proyecto o elegir responsable). */
    public function people(Request $request, Project $project): JsonResponse
    {
        $this->authorizeProject($project, 'manage');
        $q = trim((string) $request->query('q', ''));
        $users = User::withoutPlatformAdmins()->whereIn('id', Membership::where('status', 'activa')->select('user_id'))
            ->when($q !== '', fn ($w) => $w->where(fn ($x) => $x->where('name', 'ilike', '%'.addcslashes($q, '%_\\').'%')->orWhere('email', 'ilike', '%'.addcslashes($q, '%_\\').'%')))
            ->orderBy('name')->limit(20)->get(['id', 'name', 'email']);

        return response()->json(['data' => $users]);
    }
}

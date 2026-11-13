<?php

namespace App\Http\Controllers\Api\Projects;

use App\Models\Activity;
use App\Models\Deployment;
use App\Models\Issue;
use App\Models\IssueCodeLink;
use App\Models\LifecycleGate;
use App\Models\Project;
use App\Support\Audit\AuditLogger;
use App\Support\Lifecycle\Lifecycle;
use App\Support\Lifecycle\LifecycleSummaryCache;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Ciclo de vida: la vista general (todos los proyectos por fase) y, en cada proyecto, el resumen
 * de fases y puertas, la orquestación, la bitácora y la trazabilidad. Ver exige «Ver código y ciclo
 * de vida»; aprobar puertas y avanzar, «Aprobar» (o ser del Área de revisión); orquestar, «Administrar».
 */
class LifecycleController extends ProjectBaseController
{
    /** Ciclo de vida (menú general): los proyectos que la persona ve, con su fase y sus puertas. */
    public function portfolio(Request $request, Lifecycle $lifecycle): JsonResponse
    {
        $user = $request->user();
        $projects = $this->projects->visibleQuery($user)->where('status', '!=', 'archivado')->orderByRaw('lower(name)')->get()
            ->filter(fn (Project $p) => $this->projects->can($user, $p, 'code_view'));

        // S36 · D-36-4: el resumen de cada proyecto se guarda 5 minutos y se borra apenas cambia algo del proyecto.
        return response()->json(['data' => $projects->map(fn (Project $p) => LifecycleSummaryCache::remember($p, function () use ($p, $lifecycle) {
            $state = $lifecycle->evaluate($p);

            return [
                'key' => $p->key,
                'name' => $p->name,
                'model' => $state['model_name'],
                'phase' => $state['current']['name'] ?? null,
                'gates_passed' => $state['gates_passed'],
                'gates_total' => $state['gates_total'],
                'blocked_by' => $state['blocked_by'],
            ];
        }))->values()]);
    }

    public function show(Request $request, Project $project, Lifecycle $lifecycle): JsonResponse
    {
        $this->authorizeProject($project, 'code_view');
        $user = $request->user();

        return response()->json(['data' => $lifecycle->evaluate($project) + [
            'can' => [
                'approve' => $this->projects->canApproveGates($user, $project),
                'manage' => $this->projects->can($user, $project, 'manage') && ! $project->isArchived(),
            ],
            'catalog' => [
                'models' => config('lifecycle.models'),
                'checks' => config('lifecycle.checks'),
                'security' => collect(config('lifecycle.security'))->map(fn ($s) => ['name' => $s[0], 'sprint' => $s[1]]),
            ],
        ]]);
    }

    public function advance(Request $request, Project $project, Lifecycle $lifecycle, AuditLogger $audit): JsonResponse
    {
        $this->authorizeApprove($project);
        $next = $lifecycle->advance($project, $request->user());
        $audit->record('lifecycle.advance', "Avanzó el ciclo de vida de {$project->key} a «{$next->name}»", $project);

        return response()->json(['message' => "Fase aprobada. Ahora el proyecto está en «{$next->name}»."]);
    }

    public function approveGate(Request $request, Project $project, int $gate, Lifecycle $lifecycle): JsonResponse
    {
        $this->authorizeApprove($project);
        $lifecycle->approveGate($project, $this->findGate($project, $gate), $request->user(), true);

        return response()->json(['message' => 'Puerta aprobada.']);
    }

    public function revokeGate(Request $request, Project $project, int $gate, Lifecycle $lifecycle): JsonResponse
    {
        $this->authorizeApprove($project);
        $lifecycle->approveGate($project, $this->findGate($project, $gate), $request->user(), false);

        return response()->json(['message' => 'Se quitó la aprobación.']);
    }

    /**
     * Orquestación: el modelo (cambiarlo reinicia las fases), «Bloquear el avance si una puerta falla»
     * y las fases con sus puertas.
     */
    public function configure(Request $request, Project $project, Lifecycle $lifecycle, AuditLogger $audit): JsonResponse
    {
        $this->authorizeChange($project, 'manage');
        $data = $request->validate([
            'model' => ['sometimes', Rule::in(Project::LIFECYCLES)],
            'block' => ['sometimes', 'boolean'],
            'phases' => ['sometimes', 'array', 'min:1', 'max:12'],
            'phases.*.id' => ['nullable', 'integer'],
            'phases.*.name' => ['required', 'string', 'min:2', 'max:80'],
            'phases.*.gates' => ['nullable', 'array', 'max:10'],
            'phases.*.gates.*.id' => ['nullable', 'integer'],
            'phases.*.gates.*.kind' => ['required', Rule::in(LifecycleGate::KINDS)],
            'phases.*.gates.*.check_key' => ['nullable', 'string', 'max:30'],
            'phases.*.gates.*.name' => ['nullable', 'string', 'max:120'],
        ], ['phases.*.name.required' => 'Cada fase necesita un nombre.']);

        foreach ($data['phases'] ?? [] as $p) {
            foreach ($p['gates'] ?? [] as $g) {
                $valid = match ($g['kind']) {
                    'auto' => array_key_exists((string) ($g['check_key'] ?? ''), config('lifecycle.checks')),
                    'security' => array_key_exists((string) ($g['check_key'] ?? ''), config('lifecycle.security')),
                    default => trim((string) ($g['name'] ?? '')) !== '',
                };
                if (! $valid) {
                    return response()->json(['message' => 'Una puerta no es válida: las manuales necesitan nombre y las automáticas, una comprobación conocida.'], 422);
                }
            }
        }

        $message = 'Ciclo de vida guardado.';
        if (isset($data['model']) && $data['model'] !== $project->lifecycle) {
            $lifecycle->initialize($project, $data['model']);
            $project->refresh();
            $message = 'Modelo cambiado: las fases volvieron a empezar con las de '.config("lifecycle.models.{$data['model']}").'.';
            $audit->record('lifecycle.model', "Cambió el modelo del ciclo de vida de {$project->key}", $project, null, ['modelo' => $data['model']]);
        } elseif (isset($data['phases'])) {
            $lifecycle->configure($project, $data['phases']);
        }
        if (array_key_exists('block', $data) && $data['block'] !== $project->lifecycle_block) {
            $project->forceFill(['lifecycle_block' => $data['block']])->save();
            $audit->record('lifecycle.block', ($data['block'] ? 'Encendió' : 'Apagó')." «Bloquear el avance si una puerta falla» en {$project->key}", $project);
        }

        return response()->json(['message' => $message]);
    }

    /** Bitácora del ciclo: cambios de fase, puertas, versiones, despliegues y releases. */
    public function log(Project $project): JsonResponse
    {
        $this->authorizeProject($project, 'code_view');
        $page = Activity::with('user:id,name')->where('project_id', $project->id)
            ->where(fn ($q) => $q->where('action', 'like', 'lifecycle.%')->orWhere('action', 'like', 'deploy.%')->orWhere('action', 'like', 'version.%')->orWhere('action', 'like', 'release.%'))
            ->orderByDesc('id')->paginate(40);

        return response()->json([
            'data' => $page->getCollection()->map(fn (Activity $a) => ['id' => $a->id, 'at' => $a->created_at?->toIso8601String(), 'user' => $a->user?->name ?? 'Sistema', 'summary' => $a->summary, 'action' => $a->action])->values(),
            'meta' => ['page' => $page->currentPage(), 'pages' => $page->lastPage()],
        ]);
    }

    /**
     * Trazabilidad: requisito → incidencias que lo cubren → PR → pruebas (criterios cumplidos;
     * los resultados de pruebas del CI llegan en S4) → entorno más avanzado donde está desplegado.
     */
    public function traceability(Project $project): JsonResponse
    {
        $this->authorizeProject($project, 'code_view');
        $requirements = Issue::with(['coveredBy' => fn ($q) => $q->orderBy('number'), 'status:id,category'])
            ->where('project_id', $project->id)->whereHas('type', fn ($q) => $q->where('key', 'requisito'))->orderBy('number')->get();

        $issueIds = $requirements->flatMap(fn (Issue $r) => $r->coveredBy->pluck('id'))->unique()->values();
        $prs = IssueCodeLink::join('repo_pull_requests', 'repo_pull_requests.id', '=', 'issue_code_links.pull_request_id')
            ->whereIn('issue_code_links.issue_id', $issueIds)->get(['issue_code_links.issue_id', 'repo_pull_requests.number', 'repo_pull_requests.state'])->groupBy('issue_id');
        $rank = ['desarrollo' => 1, 'otro' => 1, 'staging' => 2, 'produccion' => 3];
        $deployedIn = Deployment::join('environments', 'environments.id', '=', 'deployments.environment_id')
            ->where('deployments.project_id', $project->id)->where('deployments.status', 'correcto')->whereNotNull('deployments.version_id')
            ->get(['deployments.version_id', 'environments.name', 'environments.kind'])->groupBy('version_id')
            ->map(fn ($rows) => $rows->sortByDesc(fn ($r) => $rank[$r->kind] ?? 0)->first());

        return response()->json(['data' => $requirements->map(function (Issue $r) use ($project, $prs, $deployedIn, $rank) {
            $all = collect([$r])->merge($r->coveredBy);
            $criteria = $all->flatMap(fn (Issue $i) => $i->acceptance_criteria ?? []);
            $best = $r->coveredBy->pluck('version_id')->filter()->unique()->map(fn ($v) => $deployedIn[$v] ?? null)->filter()->sortBy(fn ($d) => $rank[$d->kind] ?? 0)->first();

            return [
                'key' => $project->key.'-'.$r->number,
                'number' => $r->number,
                'title' => $r->title,
                'done' => $r->status->category === 'terminado',
                'issues' => $r->coveredBy->map(fn (Issue $i) => ['key' => $project->key.'-'.$i->number, 'number' => $i->number])->values(),
                'pull_requests' => $r->coveredBy->flatMap(fn (Issue $i) => ($prs[$i->id] ?? collect())->map(fn ($p) => ['number' => $p->number, 'state' => $p->state]))->unique('number')->sortBy('number')->values(),
                'criteria_done' => $criteria->where('done', true)->count(),
                'criteria_total' => $criteria->count(),
                'deployed' => $best?->name,
            ];
        })->values()]);
    }

    private function authorizeApprove(Project $project): void
    {
        $this->authorizeProject($project, 'code_view');
        if (! $this->projects->canApproveGates(request()->user(), $project)) {
            abort(response()->json(['message' => $project->isArchived() ? 'El proyecto está archivado: es de solo lectura.' : 'Solo quien tiene «Aprobar» (Líder, QA o el Área de revisión) aprueba puertas y avanza fases.'], 403));
        }
    }

    private function findGate(Project $project, int $gate): LifecycleGate
    {
        $model = LifecycleGate::with('phase')->whereHas('phase', fn ($q) => $q->where('project_id', $project->id))->find($gate);
        if (! $model) {
            abort(response()->json(['message' => 'No encontramos esa puerta.'], 404));
        }

        return $model;
    }
}

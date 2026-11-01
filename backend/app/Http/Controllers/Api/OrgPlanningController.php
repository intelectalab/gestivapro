<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Issue;
use App\Models\KeyResult;
use App\Models\Membership;
use App\Models\Objective;
use App\Models\Portfolio;
use App\Models\Project;
use App\Models\User;
use App\Support\Audit\AuditLogger;
use App\Support\Auth\Access;
use App\Support\Delivery\Standard;
use App\Support\Planning\Planning;
use App\Support\Projects\ProjectAccess;
use App\Support\Tenancy\OrgContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Planificación de la organización (S6): hoja de ruta, calendario general, carga de trabajo (con la
 * capacidad que fija el Administrador), objetivos con resultados clave y portafolios.
 * Cada quien ve solo los proyectos que puede ver. Objetivos y portafolios los crean el Administrador
 * y el Líder de proyectos («Crear proyectos»).
 */
class OrgPlanningController extends Controller
{
    public function __construct(private readonly ProjectAccess $projects, private readonly Access $access, private readonly Planning $planning, private readonly AuditLogger $audit) {}

    public function roadmap(Request $request): JsonResponse
    {
        $data = $request->validate(['from' => ['nullable', 'date_format:Y-m'], 'months' => ['nullable', 'integer', 'min:1', 'max:12']]);
        $from = isset($data['from']) ? Carbon::createFromFormat('Y-m-d', $data['from'].'-01')->startOfDay() : today()->startOfMonth();

        return response()->json(['data' => $this->planning->roadmap($this->visible($request), $from, $data['months'] ?? 3)]);
    }

    public function calendar(Request $request): JsonResponse
    {
        $data = $request->validate(['from' => ['nullable', 'date_format:Y-m-d'], 'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'], 'mine' => ['nullable', 'boolean']]);
        $from = isset($data['from']) ? Carbon::parse($data['from']) : today()->startOfWeek();
        $to = isset($data['to']) ? Carbon::parse($data['to']) : $from->copy()->addWeeks(2)->subDay();
        $to = $from->diffInDays($to) > 62 ? $from->copy()->addDays(62) : $to;
        $user = $request->user();
        $visible = $this->visible($request);
        $events = $this->planning->calendar($visible, $from, $to, false, ! empty($data['mine']) ? $user->id : null);
        $sec = $visible->filter(fn (Project $p) => $this->projects->can($user, $p, 'sec_view'));
        if ($sec->isNotEmpty() && empty($data['mine'])) {
            $events = array_merge($events, array_values(array_filter($this->planning->calendar($sec, $from, $to, true), fn ($e) => $e['kind'] === 'plazo')));
            usort($events, fn ($a, $b) => [$a['date'], $a['kind']] <=> [$b['date'], $b['kind']]);
        }

        return response()->json(['data' => ['from' => $from->toDateString(), 'to' => $to->toDateString(), 'events' => $events]]);
    }

    public function workload(Request $request): JsonResponse
    {
        $data = $request->validate(['week' => ['nullable', 'date_format:Y-m-d']]);
        $start = (isset($data['week']) ? Carbon::parse($data['week']) : today())->startOfWeek();

        return response()->json(['data' => [
            'week_start' => $start->toDateString(),
            'week_end' => $start->copy()->endOfWeek()->toDateString(),
            'rows' => $this->planning->weekLoad($this->visible($request), $start),
            'can_edit_capacity' => $this->access->isOrgAdmin($request->user()),
        ]]);
    }

    public function updateCapacity(Request $request, int $user): JsonResponse
    {
        if (! $this->access->isOrgAdmin($request->user())) {
            return response()->json(['message' => 'La capacidad de las personas la cambia el Administrador.'], 403);
        }
        $data = $request->validate(['capacity_hours' => ['required', 'integer', 'min:0', 'max:80']]);
        $membership = Membership::where('user_id', $user)->first();
        if (! $membership) {
            return response()->json(['message' => 'Esa persona no es de la organización.'], 404);
        }
        $before = $membership->capacity_hours;
        $membership->update($data);
        $this->audit->record('workload.capacity', 'Cambió la capacidad semanal de '.User::find($user)?->name, $membership, ['horas' => $before], ['horas' => $data['capacity_hours']]);

        return response()->json(['message' => 'Capacidad guardada.']);
    }

    // ---------- Objetivos ----------

    public function objectives(Request $request): JsonResponse
    {
        $data = $request->validate(['period' => ['nullable', 'regex:/^\d{4}-T[1-4]$/']]);
        $period = $data['period'] ?? $this->currentPeriod();
        $visible = $this->visible($request);
        $objectives = Objective::with('keyResults', 'owner:id,name')->where('period', $period)->orderBy('id')->get();

        return response()->json(['data' => [
            'period' => $period,
            'periods' => collect([$period, $this->currentPeriod()])->merge(Objective::distinct()->pluck('period'))->unique()->sortDesc()->values(),
            'objectives' => $objectives->map(fn (Objective $o) => $this->planning->objectiveRow($o, $visible))->values(),
            'metrics' => collect(Planning::METRICS)->map(fn ($label, $key) => ['key' => $key, 'label' => $label])->values(),
            'projects' => $visible->map(fn (Project $p) => ['id' => $p->id, 'key' => $p->key, 'name' => $p->name])->values(),
            'people' => Planning::people(),
            'can_manage' => $this->canManage($request->user()),
        ]]);
    }

    public function storeObjective(Request $request): JsonResponse
    {
        $this->authorizeManage($request);
        $data = $this->objectiveData($request, true);
        $objective = DB::transaction(function () use ($data, $request) {
            $o = Objective::create(collect($data)->only(['title', 'description', 'period', 'owner_id'])->all() + ['created_by' => $request->user()->id]);
            $this->syncObjective($o, $data, $request);

            return $o;
        });
        $this->audit->record('objective.create', "Creó el objetivo «{$objective->title}»", $objective);

        return response()->json(['data' => ['id' => $objective->id], 'message' => 'Objetivo creado.'], 201);
    }

    public function updateObjective(Request $request, int $objective): JsonResponse
    {
        $this->authorizeManage($request);
        $model = Objective::findOrFail($objective);
        $data = $this->objectiveData($request, false);
        DB::transaction(function () use ($model, $data, $request) {
            $model->update(collect($data)->only(['title', 'description', 'period', 'owner_id'])->all());
            $this->syncObjective($model, $data, $request);
        });
        $this->audit->record('objective.update', "Cambió el objetivo «{$model->title}»", $model);

        return response()->json(['message' => 'Objetivo guardado.']);
    }

    /** Valor de un resultado clave manual: lo puede actualizar quien administra o el responsable del objetivo. */
    public function updateKeyResult(Request $request, int $keyResult): JsonResponse
    {
        $kr = KeyResult::findOrFail($keyResult);
        $objective = Objective::findOrFail($kr->objective_id);
        if (! $this->canManage($request->user()) && $objective->owner_id !== $request->user()->id) {
            return response()->json(['message' => 'Solo el responsable del objetivo o quien administra objetivos puede actualizarlo.'], 403);
        }
        if ($kr->kind !== 'manual') {
            return response()->json(['message' => 'Este resultado se calcula solo.'], 422);
        }
        $data = $request->validate(['current' => ['required', 'numeric', 'min:0', 'max:99999999']]);
        $before = $kr->current;
        $kr->update($data);
        $this->audit->record('objective.progress', "Actualizó «{$kr->title}»", $kr, ['valor' => $before], ['valor' => $kr->current]);

        return response()->json(['message' => 'Avance guardado.']);
    }

    public function destroyObjective(Request $request, int $objective): JsonResponse
    {
        $this->authorizeManage($request);
        $model = Objective::findOrFail($objective);
        $model->delete();
        $this->audit->record('objective.delete', "Quitó el objetivo «{$model->title}»", $model);

        return response()->json(['message' => 'Objetivo quitado.']);
    }

    // ---------- Portafolios ----------

    public function portfolios(Request $request, Standard $standard): JsonResponse
    {
        $visible = $this->visible($request);
        $links = DB::table('portfolio_projects')->get()->groupBy('portfolio_id');
        $progress = $this->progress($visible);
        $lights = [];

        return response()->json(['data' => [
            'portfolios' => Portfolio::orderBy('name')->get()->map(function (Portfolio $pf) use ($visible, $links, $progress, $standard, &$lights) {
                $projects = $visible->whereIn('id', ($links[$pf->id] ?? collect())->pluck('project_id'));
                $red = $projects->where('apply_delivery_standard', true)->filter(fn (Project $p) => ($lights[$p->id] ??= $standard->evaluate($p)['light']) === 'rojo')->count();
                $total = $projects->sum(fn ($p) => $progress[$p->id]['total'] ?? 0);
                $done = $projects->sum(fn ($p) => $progress[$p->id]['done'] ?? 0);

                return ['id' => $pf->id, 'name' => $pf->name, 'description' => $pf->description, 'projects' => $projects->map(fn (Project $p) => ['id' => $p->id, 'key' => $p->key, 'name' => $p->name, 'light' => $lights[$p->id] ?? null])->values(), 'pct' => $total ? (int) round(100 * $done / $total) : 0, 'red' => $red];
            })->values(),
            'projects' => $visible->map(fn (Project $p) => ['id' => $p->id, 'key' => $p->key, 'name' => $p->name])->values(),
            'can_manage' => $this->canManage($request->user()),
        ]]);
    }

    public function storePortfolio(Request $request): JsonResponse
    {
        $this->authorizeManage($request);
        $data = $this->portfolioData($request);
        $pf = Portfolio::create(['name' => $data['name'], 'description' => $data['description'] ?? null, 'created_by' => $request->user()->id]);
        $this->syncProjects('portfolio_projects', 'portfolio_id', $pf->id, $pf->org_id, $data['project_ids'] ?? [], $request);
        $this->audit->record('portfolio.create', "Creó el portafolio «{$pf->name}»", $pf);

        return response()->json(['data' => ['id' => $pf->id], 'message' => 'Portafolio creado.'], 201);
    }

    public function updatePortfolio(Request $request, int $portfolio): JsonResponse
    {
        $this->authorizeManage($request);
        $pf = Portfolio::findOrFail($portfolio);
        $data = $this->portfolioData($request);
        $pf->update(['name' => $data['name'], 'description' => $data['description'] ?? null]);
        $this->syncProjects('portfolio_projects', 'portfolio_id', $pf->id, $pf->org_id, $data['project_ids'] ?? [], $request);
        $this->audit->record('portfolio.update', "Cambió el portafolio «{$pf->name}»", $pf);

        return response()->json(['message' => 'Portafolio guardado.']);
    }

    public function destroyPortfolio(Request $request, int $portfolio): JsonResponse
    {
        $this->authorizeManage($request);
        $pf = Portfolio::findOrFail($portfolio);
        $pf->delete();
        $this->audit->record('portfolio.delete', "Quitó el portafolio «{$pf->name}»", $pf);

        return response()->json(['message' => 'Portafolio quitado (los proyectos no cambian).']);
    }

    // ---------- Apoyo ----------

    /** @return Collection<int, Project> */
    private function visible(Request $request): Collection
    {
        return $this->projects->visibleQuery($request->user())->where('status', '!=', 'archivado')->orderBy('name')->get();
    }

    /** @return array<int, array{total: int, done: int}> */
    private function progress(Collection $projects): array
    {
        return Issue::whereIn('issues.project_id', $projects->pluck('id'))->join('workflow_states', 'workflow_states.id', '=', 'issues.status_id')->whereNull('issues.deleted_at')
            ->selectRaw("issues.project_id, count(*) as total, sum(case when workflow_states.category = 'terminado' then 1 else 0 end) as done")->groupBy('issues.project_id')->get()
            ->mapWithKeys(fn ($r) => [$r->project_id => ['total' => (int) $r->total, 'done' => (int) $r->done]])->all();
    }

    private function canManage(User $user): bool
    {
        return $this->access->isOrgAdmin($user) || in_array('projects_create', $this->access->orgPermissions($user), true);
    }

    private function authorizeManage(Request $request): void
    {
        if (! $this->canManage($request->user())) {
            abort(response()->json(['message' => 'Objetivos y portafolios los administran el Administrador y el Líder de proyectos.'], 403));
        }
    }

    private function currentPeriod(): string
    {
        return today()->year.'-T'.today()->quarter;
    }

    /** @return array<string, mixed> */
    private function objectiveData(Request $request, bool $creating): array
    {
        $req = $creating ? 'required' : 'sometimes';

        return $request->validate([
            'title' => [$req, 'string', 'min:3', 'max:200'],
            'description' => ['nullable', 'string', 'max:1000'],
            'period' => [$req, 'regex:/^\d{4}-T[1-4]$/'],
            'owner_id' => ['nullable', 'integer', Rule::exists('memberships', 'user_id')->where('org_id', app(OrgContext::class)->orgId())],
            'project_ids' => ['sometimes', 'array', 'max:50'],
            'project_ids.*' => ['integer'],
            'key_results' => [$creating ? 'required' : 'sometimes', 'array', 'min:1', 'max:8'],
            'key_results.*.id' => ['nullable', 'integer'],
            'key_results.*.title' => ['required', 'string', 'min:3', 'max:200'],
            'key_results.*.kind' => ['required', Rule::in(['manual', 'auto'])],
            'key_results.*.metric' => ['nullable', 'required_if:key_results.*.kind,auto', Rule::in(array_keys(Planning::METRICS))],
            'key_results.*.target' => ['required', 'numeric', 'min:0.01', 'max:99999999'],
            'key_results.*.current' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
            'key_results.*.unit' => ['nullable', 'string', 'max:10'],
        ], ['period.regex' => 'El periodo es un trimestre, por ejemplo 2026-T4.', 'key_results.required' => 'Agrega al menos un resultado clave.', 'owner_id.exists' => 'El responsable debe ser de la organización.']);
    }

    private function syncObjective(Objective $o, array $data, Request $request): void
    {
        if (array_key_exists('project_ids', $data)) {
            $this->syncProjects('objective_projects', 'objective_id', $o->id, $o->org_id, $data['project_ids'], $request);
        }
        if (! array_key_exists('key_results', $data)) {
            return;
        }
        $keep = [];
        foreach (array_values($data['key_results']) as $i => $kr) {
            $model = ! empty($kr['id']) ? KeyResult::where('objective_id', $o->id)->find($kr['id']) : null;
            $model ??= new KeyResult(['objective_id' => $o->id]);
            $model->fill(['title' => $kr['title'], 'kind' => $kr['kind'], 'metric' => $kr['kind'] === 'auto' ? $kr['metric'] : null, 'target' => $kr['target'], 'unit' => $kr['kind'] === 'auto' ? '%' : ($kr['unit'] ?? '%'), 'position' => $i]);
            if ($kr['kind'] === 'manual' && isset($kr['current'])) {
                $model->current = $kr['current'];
            }
            $model->save();
            $keep[] = $model->id;
        }
        KeyResult::where('objective_id', $o->id)->whereNotIn('id', $keep)->delete();
    }

    /** Solo se vinculan proyectos que la persona ve; los que no ve y ya estaban, se conservan. */
    private function syncProjects(string $table, string $column, int $id, string $orgId, array $projectIds, Request $request): void
    {
        $visible = $this->visible($request)->pluck('id');
        $wanted = $visible->intersect($projectIds);
        DB::table($table)->where($column, $id)->whereIn('project_id', $visible)->whereNotIn('project_id', $wanted)->delete();
        foreach ($wanted as $projectId) {
            DB::table($table)->insertOrIgnore(['org_id' => $orgId, $column => $id, 'project_id' => $projectId]);
        }
    }

    /** @return array<string, mixed> */
    private function portfolioData(Request $request): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:120'],
            'description' => ['nullable', 'string', 'max:500'],
            'project_ids' => ['sometimes', 'array', 'max:100'],
            'project_ids.*' => ['integer'],
        ]);
    }
}

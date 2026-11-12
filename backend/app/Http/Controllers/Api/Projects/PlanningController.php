<?php

namespace App\Http\Controllers\Api\Projects;

use App\Models\Finding;
use App\Models\IssueDependency;
use App\Models\Project;
use App\Models\ProjectMember;
use App\Models\Risk;
use App\Models\User;
use App\Support\Audit\AuditLogger;
use App\Support\Notify\Notifier;
use App\Support\Planning\Dependencies;
use App\Support\Planning\Planning;
use App\Support\Planning\WorkCalendar;
use App\Support\Projects\Activities;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use RuntimeException;

/**
 * Proyecto · Planificación (S6): Gantt, calendario, dependencias, carga del sprint y riesgos.
 * Ver: integrantes. Cambiar fechas: quien puede editar la incidencia (por la API de incidencias).
 * Dependencias: «Editar todas». Capacidad del sprint: «Administrar». Riesgos: registrar con «Crear»;
 * estado y responsable con «Administrar» o «Aprobar».
 */
class PlanningController extends ProjectBaseController
{
    public function calendar(Request $request, Project $project, Planning $planning): JsonResponse
    {
        $this->authorizeProject($project);
        [$from, $to] = $this->range($request);

        // S33b (UX-02): feriados y días hábiles del calendario laboral para sombrearlos; filtro por persona.
        $cal = WorkCalendar::forProject($project);
        $person = $request->integer('persona') ?: null;

        return response()->json(['data' => [
            'from' => $from->toDateString(), 'to' => $to->toDateString(),
            'events' => $planning->calendar(collect([$project]), $from, $to, $this->projects->can($request->user(), $project, 'sec_view'), $person),
            'calendar' => ['workdays' => $cal->workdays(), 'holidays' => $cal->holidaysBetween(CarbonImmutable::parse($from), CarbonImmutable::parse($to))],
            'can_edit' => $this->projects->can($request->user(), $project, 'edit_all') && ! $project->isArchived(),
            'reschedule' => $project->gantt_reschedule ?? 'avisar',
        ]]);
    }

    public function dependencies(Project $project, Dependencies $deps): JsonResponse
    {
        $this->authorizeProject($project);
        $data = $deps->overview($project);
        if (! $this->projects->can(request()->user(), $project, 'sec_view')) {
            $data['chain'] = [];
        }

        return response()->json(['data' => $data + ['can_edit' => $this->projects->can(request()->user(), $project, 'edit_all') && ! $project->isArchived()]]);
    }

    public function storeDependency(Request $request, Project $project, Dependencies $deps): JsonResponse
    {
        $this->authorizeChange($project, 'edit_all');
        $data = $request->validate(['blocker' => ['required', 'integer'], 'blocked' => ['required', 'integer']]);
        $blocker = $this->findIssue($project, $data['blocker']);
        $blocked = $this->findIssue($project, $data['blocked']);
        try {
            $deps->add($project, $blocker, $blocked, $request->user());
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['message' => "{$blocker->key()} bloquea a {$blocked->key()}."], 201);
    }

    public function destroyDependency(Project $project, int $dependency): JsonResponse
    {
        $this->authorizeChange($project, 'edit_all');
        $dep = IssueDependency::where('project_id', $project->id)->find($dependency);
        if (! $dep) {
            return response()->json(['message' => 'No encontramos esa dependencia.'], 404);
        }
        $dep->delete();
        Activities::log($project, null, 'issue.dependency', 'Quitó una dependencia');

        return response()->json(['message' => 'Dependencia quitada.']);
    }

    public function workload(Project $project, Planning $planning): JsonResponse
    {
        $this->authorizeProject($project);

        return response()->json(['data' => $planning->sprintLoad($project) + ['can_manage' => $this->projects->can(request()->user(), $project, 'manage') && ! $project->isArchived()]]);
    }

    public function updateCapacity(Request $request, Project $project, int $member): JsonResponse
    {
        $this->authorizeChange($project, 'manage');
        $data = $request->validate(['capacity_points' => ['nullable', 'integer', 'min:0', 'max:200']]);
        $row = ProjectMember::where('project_id', $project->id)->find($member);
        if (! $row) {
            return response()->json(['message' => 'Esa persona no es del equipo.'], 404);
        }
        $row->update($data);

        return response()->json(['message' => 'Capacidad guardada.']);
    }

    // ---------- Riesgos ----------

    public function risks(Request $request, Project $project): JsonResponse
    {
        $this->authorizeProject($project);
        $user = $request->user();
        $risks = Risk::with('owner:id,name')->where('project_id', $project->id)->orderByRaw("case status when 'cerrado' then 1 else 0 end")->orderByRaw('probability * impact desc')->orderBy('id')->get();

        // Sugerencia (S6-6): un hallazgo crítico abierto que pone en peligro la próxima entrega y no tiene riesgo.
        $suggestion = null;
        if ($this->projects->can($user, $project, 'sec_view')) {
            $critical = Finding::where('project_id', $project->id)->where('priority', 'critica')->whereIn('status', Finding::OPEN)->whereNotIn('id', Risk::where('project_id', $project->id)->whereNotNull('finding_id')->select('finding_id'));
            $count = (clone $critical)->count();
            if ($count > 0) {
                $suggestion = ['finding_id' => (clone $critical)->orderBy('due_on')->value('id'), 'title' => $count === 1 ? 'Un hallazgo crítico abierto puede retrasar la próxima entrega' : "{$count} hallazgos críticos abiertos pueden retrasar la próxima entrega", 'probability' => min(5, 2 + $count), 'impact' => 4];
            }
        }

        return response()->json(['data' => [
            'risks' => $risks->map(fn (Risk $r) => $r->only(['id', 'title', 'description', 'probability', 'impact', 'status', 'mitigation', 'finding_id']) + ['score' => $r->score(), 'owner' => $r->owner?->only(['id', 'name'])])->values(),
            'suggestion' => $suggestion,
            'people' => $this->members($project),
            'can' => ['create' => $this->projects->can($user, $project, 'create') && ! $project->isArchived(), 'manage' => $this->canManageRisks($user, $project)],
        ]]);
    }

    public function storeRisk(Request $request, Project $project, AuditLogger $audit, Notifier $notifier): JsonResponse
    {
        $this->authorizeChange($project, 'create');
        $data = $request->validate($this->riskRules(true));
        if (! empty($data['finding_id']) && ! Finding::where('project_id', $project->id)->whereKey($data['finding_id'])->exists()) {
            return response()->json(['message' => 'Ese hallazgo no es de este proyecto.'], 422);
        }
        if (! $this->canManageRisks($request->user(), $project)) {
            unset($data['status']); // quien solo registra deja el riesgo «Abierto»
        }
        $this->checkOwner($project, $data['owner_id'] ?? null);
        $risk = Risk::create($data + ['status' => 'abierto', 'project_id' => $project->id, 'created_by' => $request->user()->id]);
        Activities::log($project, null, 'risk.create', "Registró el riesgo «{$risk->title}» ({$risk->probability} × {$risk->impact})");
        $this->alertIfHigh($project, $risk, $notifier);

        return response()->json(['data' => ['id' => $risk->id], 'message' => 'Riesgo registrado.'], 201);
    }

    public function updateRisk(Request $request, Project $project, int $risk, AuditLogger $audit, Notifier $notifier): JsonResponse
    {
        $this->authorizeChange($project, 'create');
        $model = Risk::where('project_id', $project->id)->find($risk);
        if (! $model) {
            return response()->json(['message' => 'No encontramos ese riesgo.'], 404);
        }
        $data = $request->validate($this->riskRules(false));
        $manage = $this->canManageRisks($request->user(), $project);
        if (! $manage && (array_key_exists('status', $data) || array_key_exists('owner_id', $data) || $model->created_by !== $request->user()->id)) {
            return response()->json(['message' => 'Cambiar el estado o el responsable de un riesgo es para quien tiene «Administrar» o «Aprobar».'], 403);
        }
        $this->checkOwner($project, $data['owner_id'] ?? null);
        $before = $model->only(array_keys($data));
        $wasHigh = $model->score() >= 15;
        $model->update($data);
        if ($model->wasChanged()) {
            Activities::log($project, null, 'risk.update', "Cambió el riesgo «{$model->title}»".($model->wasChanged('status') ? ' a '.$model->status : ''));
            $audit->record('risk.update', "Cambió el riesgo «{$model->title}» de {$project->key}", $model, $before, $model->only(array_keys($data)));
        }
        if (! $wasHigh) {
            $this->alertIfHigh($project, $model, $notifier);
        }

        return response()->json(['message' => 'Riesgo guardado.']);
    }

    public function destroyRisk(Request $request, Project $project, int $risk, AuditLogger $audit): JsonResponse
    {
        $this->authorizeChange($project, 'create');
        if (! $this->canManageRisks($request->user(), $project)) {
            return response()->json(['message' => 'Quitar un riesgo es para quien tiene «Administrar» o «Aprobar». Puedes cerrarlo pidiéndoselo.'], 403);
        }
        $model = Risk::where('project_id', $project->id)->find($risk);
        if (! $model) {
            return response()->json(['message' => 'No encontramos ese riesgo.'], 404);
        }
        $model->delete();
        $audit->record('risk.delete', "Quitó el riesgo «{$model->title}» de {$project->key}", $model);

        return response()->json(['message' => 'Riesgo quitado.']);
    }

    private function alertIfHigh(Project $project, Risk $risk, Notifier $notifier): void
    {
        if ($risk->score() >= 15 && in_array($risk->status, ['abierto', 'mitigando'], true)) {
            $notifier->send(array_diff($notifier->projectLeads($project), [request()->user()->id]), 'risk_high', "Riesgo alto en {$project->name}: {$risk->title} ({$risk->probability} × {$risk->impact})", "/proyectos/{$project->key}/riesgos", $project, false, "risk:{$risk->id}:high");
        }
    }

    private function canManageRisks(User $user, Project $project): bool
    {
        return ! $project->isArchived() && ($this->projects->can($user, $project, 'manage') || $this->projects->can($user, $project, 'approve'));
    }

    private function checkOwner(Project $project, ?int $ownerId): void
    {
        if ($ownerId && ! ProjectMember::where('project_id', $project->id)->where('user_id', $ownerId)->exists()) {
            abort(response()->json(['message' => 'El responsable debe ser del equipo del proyecto.', 'errors' => ['owner_id' => ['Debe ser del equipo.']]], 422));
        }
    }

    /** @return list<array{id: int, name: string}> */
    private function members(Project $project): array
    {
        return ProjectMember::withoutPlatformAdmins()->with('user:id,name')->where('project_id', $project->id)->get()->map(fn ($m) => ['id' => $m->user_id, 'name' => $m->user?->name])->sortBy('name')->values()->all();
    }

    /** @return array<string, mixed> */
    private function riskRules(bool $creating): array
    {
        $req = $creating ? 'required' : 'sometimes';

        return [
            'title' => [$req, 'string', 'min:3', 'max:200'],
            'description' => ['nullable', 'string', 'max:5000'],
            'probability' => [$req, 'integer', 'min:1', 'max:5'],
            'impact' => [$req, 'integer', 'min:1', 'max:5'],
            'status' => ['sometimes', Rule::in(['abierto', 'mitigando', 'cerrado', 'ocurrio'])],
            'mitigation' => ['nullable', 'string', 'max:5000'],
            'owner_id' => ['nullable', 'integer'],
            'finding_id' => $creating ? ['nullable', 'integer'] : ['prohibited'],
        ];
    }

    /** @return array{0: Carbon, 1: Carbon} */
    private function range(Request $request): array
    {
        $data = $request->validate(['from' => ['nullable', 'date_format:Y-m-d'], 'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from']]);
        $from = isset($data['from']) ? Carbon::parse($data['from']) : today()->startOfWeek();
        $to = isset($data['to']) ? Carbon::parse($data['to']) : $from->copy()->addWeeks(2)->subDay();
        if ($from->diffInDays($to) > 62) {
            $to = $from->copy()->addDays(62);
        }

        return [$from, $to];
    }
}

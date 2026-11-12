<?php

namespace App\Http\Controllers\Api\Projects;

use App\Models\GanttBaseline;
use App\Models\GanttView;
use App\Models\Issue;
use App\Models\IssueDependency;
use App\Models\Project;
use App\Models\Version;
use App\Models\WorkCalendarSetting;
use App\Support\Audit\AuditLogger;
use App\Support\Auth\Access;
use App\Support\Planning\Gantt;
use App\Support\Planning\GanttConflict;
use App\Support\Planning\WorkCalendar;
use App\Support\Projects\Activities;
use App\Support\Reports\Exporter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use RuntimeException;

/**
 * S32 y S33 · Cronograma (kit 1.8, GAN-01 a GAN-06; acciones `gantt.*` del §7 de 18-gantt.md).
 * Ver: integrantes. Mover y fijar: quien puede editar la incidencia. Dependencias: «Editar todas».
 * Línea base: `plan_baseline` (borrarla: «Administrar», con motivo en la bitácora). Calendario: `calendar_manage`.
 * Vistas: personales para todos; compartirlas, con «Administrar». Modo de reprogramación: «Administrar».
 */
class GanttController extends ProjectBaseController
{
    public function show(Request $request, Project $project, Gantt $gantt): JsonResponse
    {
        $this->authorizeProject($project);
        $user = $request->user();
        $data = $gantt->load($project, $request->integer('linea_base') ?: null, $request->integer('version') ?: null);
        $data['views'] = GanttView::where('project_id', $project->id)->where(fn ($q) => $q->where('user_id', $user->id)->orWhere('shared', true))->orderBy('name')->get()->map(fn (GanttView $v) => ['id' => $v->id, 'name' => $v->name, 'shared' => $v->shared, 'mine' => $v->user_id === $user->id, 'config' => $v->config])->values();
        $archived = $project->isArchived();
        $data['can'] = [
            'edit' => ! $archived && $this->projects->can($user, $project, 'edit_all'),
            'create' => ! $archived && $this->projects->can($user, $project, 'create'),
            'baseline' => ! $archived && $this->projects->can($user, $project, 'plan_baseline'),
            'manage' => ! $archived && $this->projects->can($user, $project, 'manage'),
            'calendar' => ! $archived && $this->projects->can($user, $project, 'calendar_manage'),
            'export' => $this->projects->can($user, $project, 'export'),
        ];
        $data['can_edit'] = $data['can']['edit'];
        $data['me'] = $user->id;

        return response()->json(['data' => $data]);
    }

    /** gantt.task.preview: qué se movería, sin guardar. */
    public function preview(Request $request, Project $project, Gantt $gantt): JsonResponse
    {
        [$issue, $data] = $this->moveInput($request, $project);
        try {
            return response()->json(['data' => $gantt->preview($project, $issue, $data['start_on'], $data['due_on'])]);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    /** gantt.task.move: guarda el movimiento con la versión de la fila; mueve las sucesoras según el modo del proyecto. */
    public function move(Request $request, Project $project, Gantt $gantt): JsonResponse
    {
        [$issue, $data] = $this->moveInput($request, $project);
        $mode = $project->gantt_reschedule ?? 'avisar';
        $cascade = array_key_exists('cascade', $data) && $data['cascade'] !== null ? (bool) $data['cascade'] : $mode === 'automatico';
        // Revisión de seguridad: las sucesoras pueden ser de otras personas; moverlas en cadena pide «Editar todas».
        if ($cascade && ! $this->projects->can($request->user(), $project, 'edit_all')) {
            $cascade = false;
        }
        try {
            $result = $gantt->move($project, $issue, $data['start_on'], $data['due_on'], $data['row_version'] ?? null, $cascade, $request->user());
        } catch (GanttConflict $e) {
            return response()->json(['message' => $e->getMessage(), 'conflict' => true], 409);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
        $n = count($result['moved']);

        return response()->json(['message' => "{$project->key}-{$issue->number} movida".($n ? " y {$n} sucesora(s)" : '').'.', 'data' => $result]);
    }

    /** Deshacer el último movimiento: vuelve las tareas a sus fechas anteriores (con su versión). */
    public function undo(Request $request, Project $project, Gantt $gantt): JsonResponse
    {
        $this->authorizeChange($project, 'view');
        $data = $request->validate([
            'items' => ['required', 'array', 'min:1', 'max:'.Gantt::MAX_TASKS],
            'items.*.id' => ['required', 'integer'],
            'items.*.row_version' => ['required', 'integer'],
            'items.*.start_on' => ['nullable', 'date_format:Y-m-d'],
            'items.*.due_on' => ['nullable', 'date_format:Y-m-d'],
        ]);
        foreach (Issue::where('project_id', $project->id)->whereIn('id', array_column($data['items'], 'id'))->get() as $issue) {
            $issue->setRelation('project', $project);
            $this->authorizeIssueEdit($project, $issue);
        }
        try {
            $gantt->save($project, array_map(fn ($i) => ['id' => (int) $i['id'], 'row_version' => (int) $i['row_version'], 'start_on' => $i['start_on'] ?? null, 'due_on' => $i['due_on'] ?? null], $data['items']), $request->user(), 'Deshizo un movimiento del cronograma');
        } catch (GanttConflict $e) {
            return response()->json(['message' => $e->getMessage(), 'conflict' => true], 409);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['message' => 'Se deshizo el cambio.']);
    }

    /** gantt.task.set: hito, fecha fijada y avance manual. */
    public function setTask(Request $request, Project $project, int $number): JsonResponse
    {
        $issue = $this->findIssue($project, $number);
        $this->authorizeIssueEdit($project, $issue);
        $this->authorizeChange($project, 'view');
        $data = $request->validate(['is_milestone' => ['sometimes', 'boolean'], 'date_locked' => ['sometimes', 'boolean'], 'progress' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:100'], 'row_version' => ['nullable', 'integer']]);
        if (isset($data['row_version']) && (int) $issue->row_version !== (int) $data['row_version']) {
            return response()->json(['message' => "Otra persona cambió {$issue->key()} mientras la mirabas. Vuelve a cargar.", 'conflict' => true], 409);
        }
        unset($data['row_version']);
        if (! empty($data['is_milestone']) && $issue->start_on) {
            $data['due_on'] = $issue->start_on->toDateString(); // un hito dura 0: su fin es su inicio
        }
        $issue->forceFill($data)->save();
        Activities::log($project, $issue, 'gantt.task', "Cambió {$issue->key()} en el cronograma (".implode(', ', array_keys($data)).')');

        return response()->json(['message' => 'Guardado.', 'data' => ['row_version' => (int) $issue->row_version]]);
    }

    /** gantt.link.create: dependencia con tipo y desfase (RN-132). */
    public function storeLink(Request $request, Project $project, Gantt $gantt): JsonResponse
    {
        $this->authorizeChange($project, 'edit_all');
        $data = $request->validate(['from' => ['required', 'integer'], 'to' => ['required', 'integer'], 'type' => ['sometimes', Rule::in(Gantt::LINK_TYPES)], 'lag' => ['sometimes', 'integer', 'min:-365', 'max:365']]);
        $from = $this->findIssue($project, $data['from']);
        $to = $this->findIssue($project, $data['to']);
        try {
            $dep = $gantt->link($project, $from, $to, $data['type'] ?? 'FS', (int) ($data['lag'] ?? 0), $request->user());
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['message' => "{$from->key()} → {$to->key()}.", 'data' => ['id' => $dep->id]], 201);
    }

    /** gantt.link.update: cambia el tipo o el desfase. */
    public function updateLink(Request $request, Project $project, int $dependency): JsonResponse
    {
        $this->authorizeChange($project, 'edit_all');
        $data = $request->validate(['type' => ['sometimes', Rule::in(Gantt::LINK_TYPES)], 'lag' => ['sometimes', 'integer', 'min:-365', 'max:365']]);
        $dep = IssueDependency::where('project_id', $project->id)->find($dependency);
        if (! $dep) {
            return response()->json(['message' => 'No encontramos esa dependencia.'], 404);
        }
        $dep->forceFill(array_filter(['link_type' => $data['type'] ?? null, 'lag_days' => $data['lag'] ?? null], fn ($v) => $v !== null))->save();
        Activities::log($project, null, 'issue.dependency', "Cambió una dependencia a {$dep->link_type}".($dep->lag_days ? sprintf(' %+d', $dep->lag_days) : ''));

        return response()->json(['message' => 'Dependencia guardada.']);
    }

    /** gantt.baseline.create (RN-136). */
    public function storeBaseline(Request $request, Project $project, Gantt $gantt): JsonResponse
    {
        $this->authorizeChange($project, 'plan_baseline');
        $data = $request->validate(['name' => ['nullable', 'string', 'max:120'], 'version_id' => ['nullable', 'integer']]);
        $versionId = isset($data['version_id']) && Version::where('project_id', $project->id)->whereKey($data['version_id'])->exists() ? (int) $data['version_id'] : null;
        $name = trim((string) ($data['name'] ?? '')) ?: 'Línea base '.now()->setTimezone('America/Lima')->format('d/m/Y');
        $b = $gantt->baseline($project, $name, $versionId, $request->user());

        return response()->json(['message' => "Línea base «{$name}» guardada.", 'data' => ['id' => $b->id]], 201);
    }

    /** S33-2: una línea base no se edita; solo la borra quien administra el proyecto, con motivo en la bitácora. */
    public function destroyBaseline(Request $request, Project $project, int $baseline, AuditLogger $audit): JsonResponse
    {
        $this->authorizeChange($project, 'manage');
        $data = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:300']]);
        $b = GanttBaseline::where('project_id', $project->id)->find($baseline);
        if (! $b) {
            return response()->json(['message' => 'No encontramos esa línea base.'], 404);
        }
        $b->delete();
        $audit->record('gantt.baseline_deleted', "Borró la línea base «{$b->name}» de {$project->key}: {$data['reason']}", $project, ['baseline' => $b->name], ['reason' => $data['reason']]);

        return response()->json(['message' => 'Línea base borrada.']);
    }

    /** gantt.view.save (RN-138): personal; compartida solo con «Administrar». */
    public function storeView(Request $request, Project $project): JsonResponse
    {
        $this->authorizeProject($project);
        $data = $this->viewInput($request, $project);
        $view = GanttView::create(['project_id' => $project->id, 'user_id' => $request->user()->id] + $data);

        return response()->json(['message' => "Vista «{$view->name}» guardada.", 'data' => ['id' => $view->id]], 201);
    }

    public function updateView(Request $request, Project $project, int $view): JsonResponse
    {
        $this->authorizeProject($project);
        $row = $this->ownView($request, $project, $view);
        $row->update($this->viewInput($request, $project));

        return response()->json(['message' => 'Vista guardada.']);
    }

    public function destroyView(Request $request, Project $project, int $view): JsonResponse
    {
        $this->authorizeProject($project);
        $this->ownView($request, $project, $view)->delete();

        return response()->json(['message' => 'Vista borrada.']);
    }

    /** Calendario laboral del proyecto (o de la organización, para quien la administra). */
    public function calendar(Project $project): JsonResponse
    {
        $this->authorizeProject($project);
        $rows = WorkCalendarSetting::where(fn ($q) => $q->where('project_id', $project->id)->orWhereNull('project_id'))->get();
        $own = $rows->firstWhere('project_id', $project->id);
        $org = $rows->firstWhere('project_id', null);
        $year = (int) now()->year;

        return response()->json(['data' => [
            'scope' => $own ? 'proyecto' : ($org ? 'organizacion' : 'fabrica'),
            'country' => ($own ?? $org)?->country ?? 'PE',
            'workdays' => ($own ?? $org)?->workdays ?? [1, 2, 3, 4, 5],
            'org_holidays' => $org?->extra_holidays ?? [],
            'project_holidays' => $own?->extra_holidays ?? [],
            'working_days' => ($own ?? $org)?->working_days ?? [],
            'national' => collect(WorkCalendar::countryHolidays('PE', $year) + WorkCalendar::countryHolidays('PE', $year + 1))->map(fn ($name, $date) => ['date' => $date, 'name' => $name])->values(),
            'reschedule' => $project->gantt_reschedule ?? 'avisar',
            'can_org' => app(Access::class)->isOrgAdmin(request()->user()),
        ]]);
    }

    public function updateCalendar(Request $request, Project $project): JsonResponse
    {
        $this->authorizeChange($project, 'calendar_manage');
        $data = $request->validate([
            'scope' => ['required', Rule::in(['proyecto', 'organizacion'])],
            'workdays' => ['required', 'array', 'min:1', 'max:7'],
            'workdays.*' => ['integer', 'between:1,7'],
            'holidays' => ['nullable', 'array', 'max:100'],
            'holidays.*.date' => ['required', 'date_format:Y-m-d'],
            'holidays.*.name' => ['required', 'string', 'max:80'],
            'working_days' => ['nullable', 'array', 'max:50'],
            'working_days.*' => ['date_format:Y-m-d'],
        ]);
        if ($data['scope'] === 'organizacion' && ! app(Access::class)->isOrgAdmin($request->user())) {
            return response()->json(['message' => 'Solo un administrador de la organización cambia el calendario de todos.'], 403);
        }
        $projectId = $data['scope'] === 'proyecto' ? $project->id : null;
        $row = WorkCalendarSetting::where('project_id', $projectId)->when($projectId === null, fn ($q) => $q->whereNull('project_id'))->first() ?? new WorkCalendarSetting(['project_id' => $projectId]);
        $row->fill(['country' => 'PE', 'workdays' => array_values(array_unique(array_map('intval', $data['workdays']))), 'extra_holidays' => array_values($data['holidays'] ?? []), 'working_days' => array_values($data['working_days'] ?? []), 'updated_by' => $request->user()->id])->save();
        Activities::log($project, null, 'gantt.calendar', $projectId ? 'Cambió el calendario laboral del proyecto' : 'Cambió el calendario laboral de la organización');

        return response()->json(['message' => 'Calendario guardado. Las duraciones se recalculan con él.']);
    }

    /** S33-1: qué hacer con las sucesoras al mover una tarea. */
    public function updateReschedule(Request $request, Project $project): JsonResponse
    {
        $this->authorizeChange($project, 'manage');
        $data = $request->validate(['mode' => ['required', Rule::in(['avisar', 'automatico', 'nada'])]]);
        $project->forceFill(['gantt_reschedule' => $data['mode']])->save();
        Activities::log($project, null, 'gantt.reschedule', "Reprogramación de sucesoras: {$data['mode']}");

        return response()->json(['message' => 'Guardado.']);
    }

    /** gantt_schedule (RN-138): CSV o Excel con las columnas del kit. */
    public function export(Request $request, Project $project, Gantt $gantt, Exporter $exporter): Response
    {
        $this->authorizeProject($project, 'export');
        $format = $request->query('formato') === 'xlsx' ? 'xlsx' : 'csv';
        $report = $gantt->export($project, $request->integer('linea_base') ?: null);
        [$body, $type] = $format === 'xlsx' ? [$exporter->xlsx($report), 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'] : [$exporter->csv($report), 'text/csv; charset=UTF-8'];

        return response($body, 200, ['Content-Type' => $type, 'Content-Disposition' => 'attachment; filename="cronograma-'.$project->key.'.'.$format.'"']);
    }

    /** @return array{0: Issue, 1: array<string, mixed>} */
    private function moveInput(Request $request, Project $project): array
    {
        $data = $request->validate(['number' => ['required', 'integer'], 'start_on' => ['required', 'date_format:Y-m-d'], 'due_on' => ['required', 'date_format:Y-m-d', 'after_or_equal:start_on'], 'row_version' => ['nullable', 'integer'], 'cascade' => ['nullable', 'boolean']]);
        $issue = $this->findIssue($project, $data['number']);
        $this->authorizeIssueEdit($project, $issue);
        $this->authorizeChange($project, 'view');

        return [$issue, $data];
    }

    /** @return array<string, mixed> */
    private function viewInput(Request $request, Project $project): array
    {
        $data = $request->validate(['name' => ['required', 'string', 'min:2', 'max:120'], 'shared' => ['sometimes', 'boolean'], 'config' => ['required', 'array'], 'config.scale' => ['nullable', Rule::in(['dia', 'semana', 'mes', 'trimestre'])]]);
        if (! empty($data['shared']) && ! $this->projects->can($request->user(), $project, 'manage')) {
            abort(response()->json(['message' => 'Compartir una vista con el proyecto es del líder.'], 403));
        }
        if (strlen((string) json_encode($data['config'])) > 8000) {
            abort(response()->json(['message' => 'La vista es demasiado grande.'], 422));
        }

        return $data;
    }

    private function ownView(Request $request, Project $project, int $id): GanttView
    {
        $view = GanttView::where('project_id', $project->id)->find($id);
        if (! $view || ($view->user_id !== $request->user()->id && ! ($view->shared && $this->projects->can($request->user(), $project, 'manage')))) {
            abort(response()->json(['message' => 'No encontramos esa vista.'], 404));
        }

        return $view;
    }
}

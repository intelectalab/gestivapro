<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Dashboard;
use App\Models\Finding;
use App\Models\Issue;
use App\Models\Project;
use App\Models\ReportSchedule;
use App\Models\Repository;
use App\Models\Sprint;
use App\Models\TimeEntry;
use App\Models\User;
use App\Support\Ai\AiRisk;
use App\Support\Audit\AuditLogger;
use App\Support\Delivery\Standard;
use App\Support\Planning\Planning;
use App\Support\Projects\ProjectAccess;
use App\Support\Reports\Exporter;
use App\Support\Reports\Reports;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

/**
 * Centro de reportes, exportaciones, reportes programados y dashboards (S8).
 * Todo con los datos que la persona puede ver; un dashboard compartido se ve con los datos de quien mira.
 */
class ReportsController extends Controller
{
    public const WIDGETS = [
        'issues_by_state' => 'Incidencias por estado',
        'due_this_week' => 'Vencen esta semana',
        'progress' => 'Avance de proyectos',
        'hours' => 'Horas registradas',
        'workload' => 'Carga por persona',
        'burndown' => 'Burndown del sprint',
        'findings' => 'Hallazgos de seguridad abiertos',
        'sla' => 'Plazos de corrección',
        'deliveries' => 'Semáforo de entregas',
        'ai_risk' => 'Riesgo del código hecho con IA',
    ];

    public function __construct(private readonly Reports $reports, private readonly ProjectAccess $projects, private readonly AuditLogger $audit) {}

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $visible = $this->projects->visibleQuery($user)->get();
        $sees = $visible->contains(fn (Project $p) => $this->projects->can($user, $p, 'sec_view'));
        $audits = $visible->contains(fn (Project $p) => $this->projects->can($user, $p, 'audit_perform') || $this->projects->can($user, $p, 'audit_issue'));

        return response()->json(['data' => [
            'templates' => collect(Reports::TEMPLATES)->except('incidencias')->filter(fn ($t) => $t[2] === 'audit' ? $audits : (! $t[2] || $sees))->map(fn ($t, $k) => ['key' => $k, 'title' => $t[0], 'subtitle' => $t[1], 'security' => $t[2] !== false])->values(),
            'coming' => [],
            'projects' => $this->projects->visibleQuery($user)->where('status', '!=', 'archivado')->orderBy('name')->get(['key', 'name']),
            'people' => Planning::people(),
            'schedules' => ReportSchedule::where('user_id', $user->id)->orderBy('id')->get()->map(fn (ReportSchedule $s) => ['id' => $s->id, 'report' => $s->report, 'title' => Reports::TEMPLATES[$s->report][0] ?? $s->report, 'frequency' => $s->frequency, 'filters' => $s->filters, 'last_sent_at' => $s->last_sent_at?->toIso8601String(), 'last_error' => $s->last_error])->values(),
        ]]);
    }

    public function show(Request $request, string $report): JsonResponse
    {
        abort_unless(isset(Reports::TEMPLATES[$report]), 404);

        return response()->json(['data' => $this->reports->build($report, $request->user(), $this->filters($request))]);
    }

    public function export(Request $request, string $report, string $format, Exporter $exporter): Response
    {
        abort_unless(isset(Reports::TEMPLATES[$report]) && in_array($format, ['csv', 'xlsx', 'pdf'], true), 404);
        $data = $this->reports->build($report, $request->user(), $this->filters($request));
        $name = 'reporte-'.$report.'-'.now()->format('Ymd-His').'.'.$format;
        $this->audit->record('report.download', "Descargó el reporte «{$data['title']}» en ".strtoupper($format).' ('.count($data['rows']).' filas)', null, null, ['reporte' => $report, 'formato' => $format, 'filtros' => $data['filters']]);
        [$body, $type] = match ($format) {
            'csv' => [$exporter->csv($data), 'text/csv; charset=UTF-8'],
            'xlsx' => [$exporter->xlsx($data), 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'],
            'pdf' => [$exporter->pdf($data), 'application/pdf'],
        };

        return response($body, 200, ['Content-Type' => $type, 'Content-Disposition' => 'attachment; filename="'.$name.'"', 'X-Content-Type-Options' => 'nosniff']);
    }

    // ---------- Reportes programados ----------

    public function storeSchedule(Request $request): JsonResponse
    {
        $data = $request->validate([
            'report' => ['required', Rule::in(array_keys(array_diff_key(Reports::TEMPLATES, ['incidencias' => 1])))],
            'frequency' => ['required', Rule::in(['semanal', 'mensual'])],
            'filters' => ['nullable', 'array'],
        ]);
        if (ReportSchedule::where('user_id', $request->user()->id)->count() >= 10) {
            return response()->json(['message' => 'Puedes programar hasta 10 reportes.'], 422);
        }
        $filters = $this->filters(new Request($data['filters'] ?? []));
        unset($filters['from'], $filters['to']); // el periodo lo pone el envío (última semana o último mes)
        $s = ReportSchedule::create(['user_id' => $request->user()->id, 'report' => $data['report'], 'frequency' => $data['frequency'], 'filters' => $filters]);

        return response()->json(['data' => ['id' => $s->id], 'message' => 'Listo: te llegará por correo '.($data['frequency'] === 'semanal' ? 'cada lunes' : 'el día 1 de cada mes').'.'], 201);
    }

    public function destroySchedule(Request $request, int $schedule): JsonResponse
    {
        $deleted = ReportSchedule::where('user_id', $request->user()->id)->whereKey($schedule)->delete();

        return $deleted ? response()->json(['message' => 'Envío programado quitado.']) : response()->json(['message' => 'No encontramos ese envío.'], 404);
    }

    // ---------- Dashboards ----------

    public function dashboards(Request $request): JsonResponse
    {
        $user = $request->user();
        $mine = Dashboard::where('user_id', $user->id)->orderBy('position')->orderBy('id')->get();
        if ($mine->isEmpty()) {
            $mine = collect([Dashboard::create(['user_id' => $user->id, 'name' => 'Mi dashboard', 'widgets' => $this->defaultWidgets($user)])]);
        }
        $shared = Dashboard::where('shared', true)->where('user_id', '!=', $user->id)->orderBy('name')->get();
        $names = User::whereIn('id', $shared->pluck('user_id'))->get(['id', 'name'])->pluck('name', 'id');

        return response()->json(['data' => [
            'mine' => $mine->map(fn (Dashboard $d) => $d->only(['id', 'name', 'shared', 'widgets']))->values(),
            'shared' => $shared->map(fn (Dashboard $d) => $d->only(['id', 'name', 'widgets']) + ['owner' => $names[$d->user_id] ?? '—'])->values(),
            'widgets' => collect(self::WIDGETS)->map(fn ($n, $k) => ['key' => $k, 'name' => $n])->values(),
            'coming' => [],
        ]]);
    }

    public function storeDashboard(Request $request): JsonResponse
    {
        $data = $this->dashboardData($request);
        if (Dashboard::where('user_id', $request->user()->id)->count() >= 10) {
            return response()->json(['message' => 'Puedes tener hasta 10 dashboards.'], 422);
        }
        $d = Dashboard::create($data + ['user_id' => $request->user()->id, 'widgets' => $data['widgets'] ?? []]);

        return response()->json(['data' => ['id' => $d->id], 'message' => 'Dashboard creado.'], 201);
    }

    public function updateDashboard(Request $request, int $dashboard): JsonResponse
    {
        $d = Dashboard::where('user_id', $request->user()->id)->find($dashboard);
        if (! $d) {
            return response()->json(['message' => 'Solo puedes cambiar tus dashboards.'], 404);
        }
        $d->update($this->dashboardData($request, false));

        return response()->json(['message' => 'Dashboard guardado.']);
    }

    public function destroyDashboard(Request $request, int $dashboard): JsonResponse
    {
        $deleted = Dashboard::where('user_id', $request->user()->id)->whereKey($dashboard)->delete();

        return $deleted ? response()->json(['message' => 'Dashboard quitado.']) : response()->json(['message' => 'Solo puedes quitar tus dashboards.'], 404);
    }

    /** Datos de un widget, siempre con lo que ve quien mira. */
    public function widget(Request $request, string $type, Planning $planning, Standard $standard): JsonResponse
    {
        abort_unless(isset(self::WIDGETS[$type]), 404);
        $user = $request->user();
        $keys = array_filter(explode(',', (string) $request->query('projects', '')));
        $security = in_array($type, ['findings', 'sla', 'deliveries', 'ai_risk'], true);
        $projects = $this->reports->projects($user, ['projects' => $keys], $security);
        $ids = $projects->pluck('id');

        $data = match ($type) {
            'issues_by_state' => Issue::whereIn('issues.project_id', $ids)->join('workflow_states', 'workflow_states.id', '=', 'issues.status_id')->whereNull('issues.deleted_at')
                ->selectRaw('workflow_states.category as cat, count(*) as n')->groupBy('workflow_states.category')->pluck('n', 'cat')
                ->mapWithKeys(fn ($n, $c) => [['pendiente' => 'Por hacer', 'en_curso' => 'En curso', 'terminado' => 'Terminadas'][$c] ?? $c => (int) $n])->map(fn ($n, $l) => ['label' => $l, 'value' => $n])->values(),
            'due_this_week' => Issue::with('status:id,category')->whereIn('project_id', $ids)->whereBetween('due_on', [today()->toDateString(), today()->endOfWeek()->toDateString()])->whereHas('status', fn ($q) => $q->where('category', '!=', 'terminado'))->orderBy('due_on')->limit(10)->get()
                ->map(fn (Issue $i) => ['key' => $projects->firstWhere('id', $i->project_id)->key.'-'.$i->number, 'title' => $i->title, 'due_on' => $i->due_on->toDateString()])->values(),
            'progress' => collect($this->reports->build('avance', $user, ['projects' => $keys])['chart']['series']),
            'hours' => ['total' => round(TimeEntry::whereIn('project_id', $ids)->whereBetween('worked_on', [today()->startOfWeek()->toDateString(), today()->toDateString()])->sum('minutes') / 60, 1)],
            'workload' => collect($planning->weekLoad($projects, today()->startOfWeek()))->map(fn ($r) => ['label' => $r['name'], 'value' => $r['assigned'], 'max' => $r['capacity']])->values(),
            'burndown' => $this->burndownWidget($projects),
            'findings' => collect(Finding::LEVELS_NAMES)->map(fn ($label, $p) => ['label' => $label, 'value' => Finding::whereIn('project_id', $ids)->whereIn('status', Finding::OPEN)->where('priority', $p)->count(), 'tone' => $p])->values(),
            'sla' => ['overdue' => Finding::whereIn('project_id', $ids)->whereIn('status', Finding::OPEN)->whereDate('due_on', '<', today())->count(), 'soon' => Finding::whereIn('project_id', $ids)->whereIn('status', Finding::OPEN)->whereBetween('due_on', [today()->toDateString(), today()->addDays(7)->toDateString()])->count()],
            'ai_risk' => $projects->map(function (Project $p) {
                $repo = Repository::where('project_id', $p->id)->orderBy('id')->first();
                $w = $repo ? app(AiRisk::class)->window($p, $repo, now()->subDays(30), now()) : null;

                return $w && $w['score'] !== null ? ['label' => $p->name, 'value' => $w['score'], 'level' => $w['level'], 'key' => $p->key] : null;
            })->filter()->sortByDesc('value')->values(),
            'deliveries' => $projects->where('apply_delivery_standard', true)->map(fn (Project $p) => $standard->evaluate($p)['light'])->countBy()->all() + ['rojo' => 0, 'ambar' => 0, 'verde' => 0],
        };

        return response()->json(['data' => ['type' => $type, 'title' => self::WIDGETS[$type], 'data' => $data, 'projects' => $projects->count()]]);
    }

    private function burndownWidget(Collection $projects): ?array
    {
        $sprint = Sprint::whereIn('project_id', $projects->pluck('id'))->where('status', 'activo')->orderBy('ends_on')->first();
        if (! $sprint) {
            return null;
        }

        return ['sprint' => $sprint->name, 'project' => $projects->firstWhere('id', $sprint->project_id)?->key] + ($this->reports->burndown($sprint) ?? []);
    }

    /** @return list<array{type: string, projects: list<string>}> */
    private function defaultWidgets(User $user): array
    {
        $sec = $this->projects->visibleQuery($user)->get()->contains(fn (Project $p) => $this->projects->can($user, $p, 'sec_view'));
        $base = ['issues_by_state', 'due_this_week', 'progress', 'hours'];

        return array_map(fn ($t) => ['type' => $t, 'projects' => []], $sec ? [...$base, 'findings', 'deliveries'] : [...$base, 'workload']);
    }

    /** @return array<string, mixed> */
    private function dashboardData(Request $request, bool $creating = true): array
    {
        return $request->validate([
            'name' => [$creating ? 'required' : 'sometimes', 'string', 'min:2', 'max:80'],
            'shared' => ['sometimes', 'boolean'],
            'widgets' => ['sometimes', 'array', 'max:12'],
            'widgets.*.type' => ['required', Rule::in(array_keys(self::WIDGETS))],
            'widgets.*.projects' => ['nullable', 'array', 'max:50'],
            'widgets.*.projects.*' => ['string', 'max:10'],
            'position' => ['sometimes', 'integer', 'min:0', 'max:100'],
        ]);
    }

    /** @return array<string, mixed> */
    private function filters(Request $request): array
    {
        return array_filter($request->validate([
            'projects' => ['nullable', 'array', 'max:50'],
            'projects.*' => ['string', 'max:10'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'assignee_id' => ['nullable', 'integer'],
            'priority' => ['nullable', Rule::in(['critica', 'alta', 'media', 'baja'])],
            'state' => ['nullable', Rule::in(['abiertos', 'todos', 'abiertas', 'terminadas', 'todas'])],
            'q' => ['nullable', 'string', 'max:100'],
        ]), fn ($v) => $v !== null && $v !== '' && $v !== []);
    }
}

<?php

namespace App\Support\Reports;

use App\Models\Audit;
use App\Models\AuditReport;
use App\Models\Finding;
use App\Models\Issue;
use App\Models\Project;
use App\Models\Sprint;
use App\Models\SprintSnapshot;
use App\Models\TimeEntry;
use App\Models\User;
use App\Models\Vendor;
use App\Models\Version;
use App\Models\WorkflowState;
use App\Support\Delivery\Standard;
use App\Support\Projects\ProjectAccess;
use App\Support\Vendors\VendorStats;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Centro de reportes (S8-4): cada plantilla devuelve título, columnas, filas, resumen y un gráfico.
 * Siempre sobre los proyectos que la persona ve; los de seguridad, solo donde tiene «Ver seguridad».
 * Filtros comunes: proyectos (claves), periodo (desde/hasta) y responsable.
 */
class Reports
{
    public const TEMPLATES = [
        'avance' => ['Avance de proyectos', 'Porcentaje, atrasos y próximas versiones', false],
        'horas' => ['Horas por proyecto', 'Tiempo registrado frente a estimado', false],
        'sprints' => ['Sprints', 'Velocidad y burndown', false],
        'hallazgos' => ['Hallazgos de seguridad', 'Por prioridad, estado y proyecto', true],
        'sla' => ['Plazos de corrección (SLA)', 'Cumplidos y vencidos', true],
        'entregas' => ['Estado de entregas', 'Estándar mínimo por proyecto y versión', true],
        'incidencias' => ['Incidencias', 'Lista de incidencias con los filtros elegidos', false],
        // S11: solo para quien audita o emite informes en algún proyecto.
        'auditorias' => ['Auditorías', 'Estado, puntaje, dictamen y vigencia de cada auditoría', 'audit'],
        // S12: proveedores comparados por sus auditorías (mismo acceso que auditorías).
        'proveedores' => ['Proveedores', 'Puntaje medio, días para corregir y plazos cumplidos por proveedor', 'audit'],
    ];

    /** S33 (UX-03): «Cómo se calcula» cada reporte, visible junto al gráfico. */
    public const HOW = [
        'avance' => ['Avance = incidencias en un estado terminado ÷ todas las incidencias del proyecto (sin las de la papelera).', 'Atrasadas: abiertas con vencimiento anterior a hoy.', 'Próxima versión: la planificada o en curso con la fecha de entrega más cercana.'],
        'horas' => ['Horas registradas: suma del tiempo cargado en el periodo elegido.', 'Estimado: suma de las horas estimadas de las incidencias con tiempo registrado en el periodo.'],
        'sprints' => ['Velocidad: puntos de las incidencias terminadas al cerrar cada sprint.', 'Burndown: puntos pendientes al final de cada día del sprint (foto diaria).'],
        'hallazgos' => ['Hallazgos abiertos, en corrección o reabiertos, por prioridad y estado.', 'Solo de los proyectos donde tienes «Ver seguridad».'],
        'sla' => ['Cumplido: corregido antes o el mismo día de su plazo según su prioridad (Configuración › Seguridad y entrega).', 'Vencido: abierto con el plazo ya pasado, o corregido después del plazo.'],
        'entregas' => ['Semáforo del Estándar mínimo de cada proyecto: verde si cumple todos los puntos obligatorios, amarillo si falta alguno no bloqueante, rojo si falta alguno que bloquea Producción.'],
        'incidencias' => ['Lista de incidencias con los filtros elegidos, hasta 5000 filas.'],
        'auditorias' => ['Puntaje: el del informe vigente de cada auditoría (sin los reemplazados).', 'Vigencia: hasta la fecha que indica el informe.'],
        'proveedores' => ['Puntaje medio: promedio de los informes vigentes de sus auditorías.', 'Días para corregir: promedio entre que se detecta y se corrige un hallazgo.', 'Plazos cumplidos: hallazgos corregidos dentro del plazo ÷ hallazgos corregidos.'],
    ];

    public const MAX_ROWS = 5000;

    private const PRIORITY = ['critica' => 'Crítica', 'alta' => 'Alta', 'media' => 'Media', 'baja' => 'Baja'];

    public function __construct(private readonly ProjectAccess $access, private readonly Standard $standard) {}

    /**
     * @param  array{projects?: list<string>, from?: string, to?: string, assignee_id?: int, priority?: string, state?: string, q?: string}  $f
     * @return array{key: string, title: string, subtitle: string, how: list<string>, filters: array<string, string>, columns: list<string>, rows: list<list<string|int|float|null>>, summary: list<array{label: string, value: string|int}>, chart: array<string, mixed>|null}
     */
    public function build(string $key, User $user, array $f): array
    {
        [$title, $subtitle, $security] = self::TEMPLATES[$key];
        $projects = $this->projects($user, $f, $security);
        [$from, $to] = [isset($f['from']) ? Carbon::parse($f['from'])->startOfDay() : today()->startOfMonth(), isset($f['to']) ? Carbon::parse($f['to'])->endOfDay() : today()->endOfDay()];
        $data = match ($key) {
            'avance' => $this->progress($projects),
            'horas' => $this->hours($projects, $from, $to, $f['assignee_id'] ?? null),
            'sprints' => $this->sprints($projects),
            'hallazgos' => $this->findings($projects, $f),
            'sla' => $this->sla($projects, $from, $to),
            'entregas' => $this->deliveries($projects),
            'incidencias' => $this->issues($projects, $f),
            'auditorias' => $this->audits($projects),
            'proveedores' => $this->vendors($projects),
        };

        return ['key' => $key, 'title' => $title, 'subtitle' => $subtitle, 'how' => self::HOW[$key] ?? [], 'filters' => $this->describe($f, $projects, $from, $to, in_array($key, ['horas', 'sla'], true))] + $data;
    }

    /** @return Collection<int, Project> */
    public function projects(User $user, array $f, bool|string $security): Collection
    {
        $q = $this->access->visibleQuery($user)->where('status', '!=', 'archivado')->orderBy('name');
        if (! empty($f['projects'])) {
            $q->whereIn('key', array_map('strtoupper', $f['projects']));
        }

        return $q->get()->filter(fn (Project $p) => match ($security) {
            'audit' => $this->access->can($user, $p, 'audit_perform') || $this->access->can($user, $p, 'audit_issue'),
            true => $this->access->can($user, $p, 'sec_view'),
            default => true,
        })->values();
    }

    private function vendors(Collection $projects): array
    {
        $ids = $projects->pluck('id')->all();
        $stats = app(VendorStats::class);
        $rows = Vendor::whereIn('id', Audit::whereIn('project_id', $ids ?: [0])->whereNotNull('vendor_id')->select('vendor_id'))->orderBy('name')->get()
            ->map(fn (Vendor $v) => $stats->for($v, $ids))
            ->map(fn ($s) => [$s['name'], $s['audits'], $s['score'] ?? '', $s['days_to_fix'] ?? '', $s['sla_pct'] === null ? '' : $s['sla_pct'].' %', ['sube' => 'Mejora', 'baja' => 'Empeora', 'igual' => 'Igual'][$s['trend']] ?? ''])->values()->all();

        return ['columns' => ['Proveedor', 'Auditorías', 'Puntaje medio', 'Días para corregir', 'SLA cumplido', 'Tendencia'], 'rows' => $rows,
            'summary' => [['label' => 'Proveedores', 'value' => count($rows)]],
            'chart' => ['kind' => 'bar', 'max' => 100, 'series' => array_values(array_filter(array_map(fn ($r) => $r[2] === '' ? null : ['label' => $r[0], 'value' => $r[2]], $rows)))]];
    }

    private function audits(Collection $projects): array
    {
        $keys = $projects->pluck('key', 'id');
        $all = Audit::with('scopes.standard:id,code,name')->whereIn('project_id', $projects->pluck('id')->all() ?: [0])->orderByDesc('code')->limit(self::MAX_ROWS)->get();
        $reports = AuditReport::whereIn('audit_id', $all->pluck('id')->all() ?: [0])->where('status', '!=', 'reemplazado')->get()->keyBy('audit_id');
        $rows = $all->map(function (Audit $a) use ($keys, $reports) {
            $r = $reports[$a->id] ?? null;

            return [$a->code, $keys[$a->project_id], $a->title, $a->client_name, $a->provider_name, Audit::STATUSES[$a->status], $r ? $this->num($r->score) : '', $r ? Audit::VERDICTS[$r->verdict] : '', $r?->valid_until?->format('d/m/Y'), $r ? AuditReport::STATUSES[$r->publicState()] : ''];
        })->values()->all();
        $by = $reports->filter(fn ($r) => $r->publicState() === 'vigente')->countBy('verdict');

        return ['columns' => ['Código', 'Proyecto', 'Auditoría', 'Cliente', 'Proveedor', 'Estado', 'Puntaje', 'Dictamen', 'Vigencia', 'Informe'], 'rows' => $rows,
            'summary' => [['label' => 'Auditorías', 'value' => count($rows)], ['label' => 'Informes vigentes', 'value' => $by->sum()], ['label' => 'En curso', 'value' => $all->whereIn('status', ['planificada', 'en_ejecucion', 'en_revision'])->count()]],
            'chart' => ['kind' => 'donut', 'series' => collect(Audit::VERDICTS)->map(fn ($n, $k) => ['label' => $n, 'value' => (int) ($by[$k] ?? 0), 'tone' => ['aprobado' => 'ok', 'observaciones' => 'media', 'no_aprobado' => 'critica'][$k]])->values()->all()]];
    }

    private function progress(Collection $projects): array
    {
        $rows = [];
        $chart = [];
        foreach ($projects as $p) {
            $issues = Issue::with('status:id,category')->where('project_id', $p->id)->get(['id', 'status_id', 'due_on']);
            $done = $issues->filter(fn ($i) => $i->status?->category === 'terminado')->count();
            $late = $issues->filter(fn ($i) => $i->status?->category !== 'terminado' && $i->due_on && $i->due_on->lt(today()))->count();
            $pct = $issues->count() ? (int) round(100 * $done / $issues->count()) : 0;
            $next = Version::where('project_id', $p->id)->whereIn('status', ['planificada', 'en_curso'])->whereNotNull('release_on')->orderBy('release_on')->first();
            $rows[] = [$p->key, $p->name, $issues->count(), $done, $pct.' %', $late, $next ? "{$next->name} · {$next->release_on->format('d/m/Y')}" : '—'];
            $chart[] = ['label' => $p->name, 'value' => $pct];
        }

        return ['columns' => ['Clave', 'Proyecto', 'Incidencias', 'Terminadas', 'Avance', 'Atrasadas', 'Próxima versión'], 'rows' => $rows,
            'summary' => [['label' => 'Proyectos', 'value' => count($rows)], ['label' => 'Incidencias atrasadas', 'value' => array_sum(array_column($rows, 5))]],
            'chart' => ['kind' => 'bar', 'unit' => '%', 'max' => 100, 'series' => $chart]];
    }

    private function hours(Collection $projects, Carbon $from, Carbon $to, ?int $assignee): array
    {
        $ids = $projects->pluck('id');
        $logged = TimeEntry::whereIn('project_id', $ids)->whereBetween('worked_on', [$from->toDateString(), $to->toDateString()])->when($assignee, fn ($q) => $q->where('user_id', $assignee))->selectRaw('project_id, sum(minutes) as m')->groupBy('project_id')->pluck('m', 'project_id');
        $estimate = Issue::whereIn('project_id', $ids)->when($assignee, fn ($q) => $q->where('assignee_id', $assignee))->selectRaw('project_id, sum(coalesce(estimate_hours,0)) as h')->groupBy('project_id')->pluck('h', 'project_id');
        $rows = $projects->map(fn (Project $p) => [$p->key, $p->name, round(((int) ($logged[$p->id] ?? 0)) / 60, 1), round((float) ($estimate[$p->id] ?? 0), 1)])->values()->all();

        return ['columns' => ['Clave', 'Proyecto', 'Horas registradas', 'Horas estimadas (todas)'], 'rows' => $rows,
            'summary' => [['label' => 'Horas registradas', 'value' => $this->num(array_sum(array_column($rows, 2)))], ['label' => 'Horas estimadas', 'value' => $this->num(array_sum(array_column($rows, 3)))]],
            'chart' => ['kind' => 'bar', 'unit' => 'h', 'series' => array_map(fn ($r) => ['label' => $r[1], 'value' => $r[2]], $rows)]];
    }

    private function sprints(Collection $projects): array
    {
        $rows = [];
        $velocity = [];
        foreach (Sprint::whereIn('project_id', $projects->pluck('id'))->orderBy('starts_on')->get() as $s) {
            [$total, $done] = $this->sprintPoints($s);
            $p = $projects->firstWhere('id', $s->project_id);
            $rows[] = [$p->key, $s->name, $s->starts_on?->format('d/m/Y') ?? '—', $s->ends_on?->format('d/m/Y') ?? '—', ['planificado' => 'Planificado', 'activo' => 'Activo', 'cerrado' => 'Cerrado'][$s->status] ?? $s->status, $total, $done];
            if ($s->status === 'cerrado') {
                $velocity[] = ['label' => "{$p->key} {$s->name}", 'value' => $done];
            }
        }

        return ['columns' => ['Proyecto', 'Sprint', 'Inicio', 'Fin', 'Estado', 'Puntos comprometidos', 'Puntos terminados'], 'rows' => $rows,
            'summary' => [['label' => 'Sprints cerrados', 'value' => count($velocity)], ['label' => 'Velocidad media', 'value' => $velocity ? $this->num(array_sum(array_column($velocity, 'value')) / count($velocity)) : '—']],
            'chart' => ['kind' => 'bar', 'unit' => 'pts', 'series' => $velocity]];
    }

    /** @return array{0: int, 1: int} puntos totales y terminados del sprint */
    public function sprintPoints(Sprint $s): array
    {
        $issues = Issue::with('status:id,category')->where('sprint_id', $s->id)->get(['id', 'status_id', 'points']);

        return [(int) $issues->sum('points'), (int) $issues->filter(fn ($i) => $i->status?->category === 'terminado')->sum('points')];
    }

    /**
     * Burndown: con fotos diarias si las hay; si no, aproximado con las fechas de cierre (S8-6).
     *
     * @return array{exact: bool, days: list<array{day: string, remaining: int, ideal: float}>, total: int}|null
     */
    public function burndown(Sprint $s): ?array
    {
        if (! $s->starts_on || ! $s->ends_on) {
            return null;
        }
        $snaps = SprintSnapshot::where('sprint_id', $s->id)->orderBy('day')->get()->keyBy(fn ($x) => $x->day->toDateString());
        [$total] = $this->sprintPoints($s);
        $resolved = Issue::where('sprint_id', $s->id)->whereNotNull('resolved_at')->get(['points', 'resolved_at']);
        $days = [];
        $n = max(1, $s->starts_on->diffInDays($s->ends_on));
        for ($d = $s->starts_on->copy(), $i = 0; $d->lte($s->ends_on) && $d->lte(today()); $d->addDay(), $i++) {
            $key = $d->toDateString();
            $remaining = isset($snaps[$key]) ? $snaps[$key]->total_points - $snaps[$key]->done_points : $total - (int) $resolved->filter(fn ($x) => $x->resolved_at->toDateString() <= $key)->sum('points');
            $days[] = ['day' => $key, 'remaining' => max(0, $remaining), 'ideal' => round($total * (1 - $i / $n), 1)];
        }

        return ['exact' => $snaps->isNotEmpty(), 'days' => $days, 'total' => $total];
    }

    private function findings(Collection $projects, array $f): array
    {
        $q = Finding::with('asset:id,name')->whereIn('project_id', $projects->pluck('id'));
        if (! empty($f['priority'])) {
            $q->where('priority', $f['priority']);
        }
        if (($f['state'] ?? 'abiertos') === 'abiertos') {
            $q->whereIn('status', Finding::OPEN);
        }
        $all = (clone $q)->orderByRaw("case priority when 'critica' then 0 when 'alta' then 1 when 'media' then 2 else 3 end")->orderBy('due_on')->limit(self::MAX_ROWS)->get();
        $keys = $projects->pluck('key', 'id');
        $rows = $all->map(fn (Finding $x) => [$keys[$x->project_id], '#'.$x->id, $x->title, self::PRIORITY[$x->priority] ?? $x->priority, Finding::STATUSES[$x->status] ?? $x->status, $x->asset?->name, $x->due_on?->format('d/m/Y'), $x->isOpen() && $x->due_on?->lt(today()) ? 'Vencido' : ''])->values()->all();
        $by = $all->countBy('priority');

        return ['columns' => ['Proyecto', 'Hallazgo', 'Título', 'Prioridad', 'Estado', 'Activo', 'Plazo', 'SLA'], 'rows' => $rows,
            'summary' => collect(self::PRIORITY)->map(fn ($n, $k) => ['label' => $n, 'value' => (int) ($by[$k] ?? 0)])->values()->all(),
            'chart' => ['kind' => 'donut', 'series' => collect(self::PRIORITY)->map(fn ($n, $k) => ['label' => $n, 'value' => (int) ($by[$k] ?? 0), 'tone' => $k])->values()->all()]];
    }

    private function sla(Collection $projects, Carbon $from, Carbon $to): array
    {
        $ids = $projects->pluck('id');
        $keys = $projects->pluck('key', 'id');
        $closed = Finding::whereIn('project_id', $ids)->where('status', 'cerrado')->whereBetween('closed_at', [$from, $to])->get();
        $inTime = $closed->filter(fn ($x) => $x->due_on && $x->closed_at->toDateString() <= $x->due_on->toDateString())->count();
        $overdue = Finding::whereIn('project_id', $ids)->whereIn('status', Finding::OPEN)->whereDate('due_on', '<', today())->orderBy('due_on')->limit(self::MAX_ROWS)->get();
        $rows = $overdue->map(fn (Finding $x) => [$keys[$x->project_id], '#'.$x->id, $x->title, self::PRIORITY[$x->priority] ?? $x->priority, $x->due_on->format('d/m/Y'), $x->due_on->diffInDays(today()).' días'])->values()->all();

        return ['columns' => ['Proyecto', 'Hallazgo', 'Título', 'Prioridad', 'Plazo', 'Vencido hace'], 'rows' => $rows,
            'summary' => [['label' => 'Cerrados en el periodo', 'value' => $closed->count()], ['label' => 'Dentro del plazo', 'value' => $closed->count() ? round(100 * $inTime / $closed->count()).' %' : '—'], ['label' => 'Vencidos hoy', 'value' => count($rows)]],
            'chart' => ['kind' => 'donut', 'series' => [['label' => 'Cerrados a tiempo', 'value' => $inTime, 'tone' => 'ok'], ['label' => 'Cerrados tarde', 'value' => $closed->count() - $inTime, 'tone' => 'alta'], ['label' => 'Vencidos abiertos', 'value' => count($rows), 'tone' => 'critica']]]];
    }

    private function deliveries(Collection $projects): array
    {
        $rows = [];
        $count = ['rojo' => 0, 'ambar' => 0, 'verde' => 0];
        foreach ($projects->where('apply_delivery_standard', true) as $p) {
            $e = $this->standard->evaluate($p);
            $count[$e['light']]++;
            $rows[] = [$p->key, $p->name, ['rojo' => 'Rojo', 'ambar' => 'Ámbar', 'verde' => 'Verde'][$e['light']], $e['version']['name'] ?? '—', isset($e['version']['release_on']) ? Carbon::parse($e['version']['release_on'])->format('d/m/Y') : '—', "{$e['pass_count']} de {$e['total']}", $e['blockers']->implode(', '), $e['blocking_count'], $e['override'] ? 'Forzada' : ''];
        }

        return ['columns' => ['Clave', 'Proyecto', 'Semáforo', 'Versión', 'Entrega', 'Puntos', 'Pendientes', 'Hallazgos que bloquean', 'Forzada'], 'rows' => $rows,
            'summary' => [['label' => 'En rojo', 'value' => $count['rojo']], ['label' => 'En ámbar', 'value' => $count['ambar']], ['label' => 'En verde', 'value' => $count['verde']]],
            'chart' => ['kind' => 'donut', 'series' => [['label' => 'Rojo', 'value' => $count['rojo'], 'tone' => 'critica'], ['label' => 'Ámbar', 'value' => $count['ambar'], 'tone' => 'media'], ['label' => 'Verde', 'value' => $count['verde'], 'tone' => 'ok']]]];
    }

    private function issues(Collection $projects, array $f): array
    {
        $keys = $projects->pluck('key', 'id');
        $q = Issue::with(['status:id,name,category', 'assignee:id,name', 'type:id,name'])->whereIn('project_id', $projects->pluck('id'));
        if (! empty($f['priority'])) {
            $q->where('priority', $f['priority']);
        }
        if (! empty($f['assignee_id'])) {
            $q->where('assignee_id', $f['assignee_id']);
        }
        if (! empty($f['q'])) {
            $q->where('title', 'ilike', '%'.str_replace(['%', '_'], ['\%', '\_'], $f['q']).'%');
        }
        $done = WorkflowState::where('category', 'terminado')->select('id');
        match ($f['state'] ?? 'todas') {
            'abiertas' => $q->whereNotIn('status_id', $done),
            'terminadas' => $q->whereIn('status_id', $done),
            default => null,
        };
        $rows = $q->orderBy('project_id')->orderBy('number')->limit(self::MAX_ROWS)->get()->map(fn (Issue $i) => [$keys[$i->project_id].'-'.$i->number, $i->title, $i->type?->name, self::PRIORITY[$i->priority] ?? $i->priority, $i->status?->name, $i->assignee?->name, $i->points, $i->estimate_hours, $i->due_on?->format('d/m/Y')])->values()->all();

        return ['columns' => ['Clave', 'Título', 'Tipo', 'Prioridad', 'Estado', 'Responsable', 'Puntos', 'Horas est.', 'Vence'], 'rows' => $rows,
            'summary' => [['label' => 'Incidencias', 'value' => count($rows)]], 'chart' => null];
    }

    /** @return array<string, string> */
    private function describe(array $f, Collection $projects, Carbon $from, Carbon $to, bool $period): array
    {
        $out = ['Proyectos' => empty($f['projects']) ? 'Todos los que ves ('.$projects->count().')' : $projects->pluck('key')->implode(', ')];
        if ($period) {
            $out['Periodo'] = $from->format('d/m/Y').' – '.$to->format('d/m/Y');
        }
        if (! empty($f['assignee_id'])) {
            $out['Responsable'] = (string) User::find($f['assignee_id'], ['id', 'name'])?->name;
        }

        return $out;
    }

    private function num(float $n): string
    {
        return rtrim(rtrim(number_format($n, 1, ',', '.'), '0'), ',');
    }
}

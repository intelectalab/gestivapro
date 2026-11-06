<?php

namespace App\Support\Planning;

use App\Models\Finding;
use App\Models\Issue;
use App\Models\IssueDependency;
use App\Models\KeyResult;
use App\Models\Membership;
use App\Models\Objective;
use App\Models\Project;
use App\Models\ProjectMember;
use App\Models\Sprint;
use App\Models\TimeEntry;
use App\Models\User;
use App\Models\Version;
use App\Support\Delivery\Standard;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Cálculos de planificación (S6): Gantt, calendario, hoja de ruta, carga de trabajo y medidas
 * automáticas de los resultados clave. Todo se limita a los proyectos que recibe (los visibles).
 */
class Planning
{
    public const METRICS = [
        'issues_done' => 'Avance de las incidencias de los proyectos vinculados',
        'deliveries_green' => 'Entregas con el Estándar mínimo en verde',
        'critical_in_sla' => 'Hallazgos críticos corregidos dentro del plazo',
        'versions_on_time' => 'Versiones liberadas a tiempo',
    ];

    public function __construct(private readonly Standard $standard) {}

    /** @return array<string, mixed> */
    public function gantt(Project $project): array
    {
        $issues = Issue::with(['status:id,name,category', 'assignee:id,name', 'type:id,key,name,color'])->where('project_id', $project->id)->orderBy('rank')->limit(1000)->get();
        $deps = IssueDependency::where('project_id', $project->id)->get(['id', 'blocker_id', 'blocked_id']);
        $byId = $issues->keyBy('id');
        $row = fn (Issue $i) => ['id' => $i->id, 'number' => $i->number, 'key' => $project->key.'-'.$i->number, 'title' => $i->title, 'start_on' => $i->start_on?->toDateString(), 'due_on' => $i->due_on?->toDateString(), 'done' => $i->status?->category === 'terminado', 'status' => $i->status?->name, 'assignee' => $i->assignee?->name, 'sprint_id' => $i->sprint_id, 'version_id' => $i->version_id, 'type' => $i->type?->only(['key', 'name', 'color'])];

        return [
            'sprints' => Sprint::where('project_id', $project->id)->orderBy('starts_on')->get(['id', 'name', 'starts_on', 'ends_on', 'status'])->map(fn (Sprint $s) => ['id' => $s->id, 'name' => $s->name, 'start_on' => $s->starts_on?->toDateString(), 'end_on' => $s->ends_on?->toDateString(), 'status' => $s->status])->values(),
            'versions' => Version::where('project_id', $project->id)->where('status', '!=', 'cancelada')->orderBy('release_on')->get(['id', 'name', 'release_on', 'status'])->map(fn (Version $v) => ['id' => $v->id, 'name' => $v->name, 'release_on' => $v->release_on?->toDateString(), 'status' => $v->status])->values(),
            'issues' => $issues->filter(fn (Issue $i) => $i->start_on && $i->due_on)->map($row)->values(),
            'undated' => $issues->filter(fn (Issue $i) => ! ($i->start_on && $i->due_on) && $i->status?->category !== 'terminado')->map($row)->values(),
            'dependencies' => $deps->filter(fn ($d) => isset($byId[$d->blocker_id], $byId[$d->blocked_id]))->map(function ($d) use ($byId) {
                $a = $byId[$d->blocker_id];
                $b = $byId[$d->blocked_id];

                return ['id' => $d->id, 'from' => $a->id, 'to' => $b->id, 'conflict' => $a->status?->category !== 'terminado' && $a->due_on && $b->start_on && $b->start_on->lt($a->due_on)];
            })->values(),
        ];
    }

    /**
     * Calendario: vencimientos de incidencias, plazos de hallazgos, entregas y sprints entre dos fechas.
     *
     * @param  Collection<int, Project>  $projects
     * @return list<array<string, mixed>>
     */
    public function calendar(Collection $projects, Carbon $from, Carbon $to, bool $withFindings, ?int $assigneeId = null): array
    {
        $ids = $projects->pluck('id');
        $keys = $projects->pluck('key', 'id');
        $range = [$from->toDateString(), $to->toDateString()];
        $events = [];

        Issue::with('status:id,category')->whereIn('project_id', $ids)->whereBetween('due_on', $range)->when($assigneeId, fn ($q) => $q->where('assignee_id', $assigneeId))->get()
            ->each(function (Issue $i) use (&$events, $keys) {
                $events[] = ['date' => $i->due_on->toDateString(), 'kind' => 'incidencia', 'title' => "{$keys[$i->project_id]}-{$i->number} {$i->title}", 'link' => "/proyectos/{$keys[$i->project_id]}/incidencias/{$i->number}", 'done' => $i->status?->category === 'terminado', 'late' => $i->status?->category !== 'terminado' && $i->due_on->lt(today())];
            });
        Version::whereIn('project_id', $ids)->whereIn('status', ['planificada', 'en_curso'])->whereBetween('release_on', $range)->get()
            ->each(function (Version $v) use (&$events, $keys) {
                $events[] = ['date' => $v->release_on->toDateString(), 'kind' => 'entrega', 'title' => "Entrega {$keys[$v->project_id]} {$v->name}", 'link' => "/proyectos/{$keys[$v->project_id]}/entrega?version_id={$v->id}", 'done' => false, 'late' => false];
            });
        Sprint::whereIn('project_id', $ids)->where('status', '!=', 'cerrado')->whereBetween('ends_on', $range)->get()
            ->each(function (Sprint $s) use (&$events, $keys) {
                $events[] = ['date' => $s->ends_on->toDateString(), 'kind' => 'sprint', 'title' => "Termina {$s->name} ({$keys[$s->project_id]})", 'link' => "/proyectos/{$keys[$s->project_id]}/backlog", 'done' => false, 'late' => false];
            });
        if ($withFindings) {
            Finding::whereIn('project_id', $ids)->whereIn('status', Finding::OPEN)->whereBetween('due_on', $range)->get()
                ->each(function (Finding $f) use (&$events, $keys) {
                    $events[] = ['date' => $f->due_on->toDateString(), 'kind' => 'plazo', 'title' => "Plazo hallazgo #{$f->id} ({$keys[$f->project_id]}): {$f->title}", 'link' => "/proyectos/{$keys[$f->project_id]}/seguridad/hallazgos/{$f->id}", 'done' => false, 'late' => $f->due_on->lt(today())];
                });
        }
        usort($events, fn ($a, $b) => [$a['date'], $a['kind']] <=> [$b['date'], $b['kind']]);

        return $events;
    }

    /**
     * Hoja de ruta: versiones de los proyectos por mes.
     *
     * @param  Collection<int, Project>  $projects
     * @return array<string, mixed>
     */
    public function roadmap(Collection $projects, Carbon $from, int $months): array
    {
        $to = $from->copy()->addMonths($months)->subDay();
        $versions = Version::whereIn('project_id', $projects->pluck('id'))->where('status', '!=', 'cancelada')->whereBetween('release_on', [$from->toDateString(), $to->toDateString()])->orderBy('release_on')->get()->groupBy('project_id');

        return [
            'months' => collect(range(0, $months - 1))->map(fn ($n) => $from->copy()->addMonths($n)->format('Y-m'))->values(),
            'rows' => $projects->map(fn (Project $p) => ['key' => $p->key, 'name' => $p->name, 'versions' => ($versions[$p->id] ?? collect())->map(fn (Version $v) => ['id' => $v->id, 'name' => $v->name, 'release_on' => $v->release_on->toDateString(), 'status' => $v->status, 'late' => $v->status !== 'liberada' && $v->release_on->lt(today())])->values()])
                ->filter(fn ($r) => $r['versions']->isNotEmpty())->values(),
        ];
    }

    /**
     * Carga de la semana (S6-4): horas estimadas de lo asignado y abierto que vence en la semana, frente
     * a la capacidad; al lado, las horas registradas.
     *
     * @param  Collection<int, Project>  $projects
     * @return list<array<string, mixed>>
     */
    public function weekLoad(Collection $projects, Carbon $weekStart): array
    {
        $weekEnd = $weekStart->copy()->endOfWeek();
        $ids = $projects->pluck('id');
        $members = Membership::withoutPlatformAdmins()->with('user:id,name')->where('status', 'activa')->get();
        $userIds = ProjectMember::whereIn('project_id', $ids)->pluck('user_id')->unique();
        $estimates = Issue::whereIn('project_id', $ids)->whereIn('assignee_id', $userIds)->whereBetween('due_on', [$weekStart->toDateString(), $weekEnd->toDateString()])
            ->whereHas('status', fn ($q) => $q->where('category', '!=', 'terminado'))->selectRaw('assignee_id, sum(coalesce(estimate_hours, 0)) as hours, count(*) as n, sum(case when estimate_hours is null then 1 else 0 end) as missing')->groupBy('assignee_id')->get()->keyBy('assignee_id');
        $logged = TimeEntry::whereIn('project_id', $ids)->whereBetween('worked_on', [$weekStart->toDateString(), $weekEnd->toDateString()])->selectRaw('user_id, sum(minutes) as m')->groupBy('user_id')->pluck('m', 'user_id');

        return $members->filter(fn (Membership $m) => $userIds->contains($m->user_id))->map(function (Membership $m) use ($estimates, $logged) {
            $e = $estimates[$m->user_id] ?? null;
            $hours = round((float) ($e->hours ?? 0), 1);

            return ['user_id' => $m->user_id, 'name' => $m->user?->name, 'capacity' => (int) $m->capacity_hours, 'assigned' => $hours, 'issues' => (int) ($e->n ?? 0), 'without_estimate' => (int) ($e->missing ?? 0), 'logged' => round(((int) ($logged[$m->user_id] ?? 0)) / 60, 1), 'pct' => $m->capacity_hours > 0 ? (int) round(100 * $hours / $m->capacity_hours) : 0];
        })->sortByDesc('pct')->values()->all();
    }

    /** @return array<string, mixed> carga del proyecto: puntos del sprint activo por persona frente a su capacidad en puntos */
    public function sprintLoad(Project $project): array
    {
        $sprint = Sprint::where('project_id', $project->id)->where('status', 'activo')->first()
            ?? Sprint::where('project_id', $project->id)->where('status', 'planificado')->orderBy('id')->first();
        $members = ProjectMember::withoutPlatformAdmins()->with('user:id,name', 'role:id,name')->where('project_id', $project->id)->get();
        $points = $sprint ? Issue::where('sprint_id', $sprint->id)->whereNotNull('assignee_id')->selectRaw('assignee_id, sum(coalesce(points, 0)) as p, count(*) as n')->groupBy('assignee_id')->get()->keyBy('assignee_id') : collect();
        $unassigned = $sprint ? (int) Issue::where('sprint_id', $sprint->id)->whereNull('assignee_id')->sum('points') : 0;

        return [
            'sprint' => $sprint ? ['id' => $sprint->id, 'name' => $sprint->name, 'start_on' => $sprint->starts_on?->toDateString(), 'end_on' => $sprint->ends_on?->toDateString()] : null,
            'rows' => $members->map(fn (ProjectMember $m) => ['member_id' => $m->id, 'user_id' => $m->user_id, 'name' => $m->user?->name, 'role' => $m->role?->name, 'points' => (int) ($points[$m->user_id]->p ?? 0), 'issues' => (int) ($points[$m->user_id]->n ?? 0), 'capacity' => $m->capacity_points])
                ->filter(fn ($r) => $r['points'] > 0 || $r['capacity'] !== null)->sortByDesc('points')->values(),
            'unassigned_points' => $unassigned,
        ];
    }

    /**
     * Valor actual de un resultado clave (en %, salvo los manuales con su unidad).
     *
     * @param  Collection<int, Project>  $projects  proyectos vinculados al objetivo que la persona ve
     */
    public function keyResultValue(KeyResult $kr, Collection $projects): ?float
    {
        if ($kr->kind === 'manual') {
            return $kr->current;
        }
        $ids = $projects->pluck('id');
        if ($ids->isEmpty()) {
            return null;
        }

        return match ($kr->metric) {
            'issues_done' => $this->pct(Issue::whereIn('issues.project_id', $ids)->join('workflow_states', 'workflow_states.id', '=', 'issues.status_id')->where('workflow_states.category', 'terminado')->count(), Issue::whereIn('project_id', $ids)->count()),
            'deliveries_green' => $this->pct($projects->where('apply_delivery_standard', true)->filter(fn (Project $p) => $this->standard->evaluate($p)['light'] === 'verde')->count(), $projects->where('apply_delivery_standard', true)->count()),
            'critical_in_sla' => $this->pct(
                Finding::whereIn('project_id', $ids)->where('priority', 'critica')->where('status', 'cerrado')->whereRaw('closed_at::date <= due_on')->count(),
                Finding::whereIn('project_id', $ids)->where('priority', 'critica')->where(fn ($q) => $q->where('status', 'cerrado')->orWhere(fn ($w) => $w->whereIn('status', Finding::OPEN)->whereDate('due_on', '<', today())))->count(),
            ),
            'versions_on_time' => $this->pct(
                Version::whereIn('project_id', $ids)->where('status', 'liberada')->whereNotNull('release_on')->whereRaw('released_at::date <= release_on')->count(),
                Version::whereIn('project_id', $ids)->where('status', 'liberada')->whereNotNull('release_on')->count(),
            ),
            default => null,
        };
    }

    /** @return array<string, mixed> */
    public function objectiveRow(Objective $o, Collection $visible): array
    {
        $linked = $visible->whereIn('id', DB::table('objective_projects')->where('objective_id', $o->id)->pluck('project_id'));
        $krs = $o->keyResults->map(function (KeyResult $kr) use ($linked) {
            $value = $this->keyResultValue($kr, $linked);
            $progress = $value === null || $kr->target <= 0 ? null : (int) min(100, round(100 * $value / $kr->target));

            return ['id' => $kr->id, 'title' => $kr->title, 'kind' => $kr->kind, 'metric' => $kr->metric, 'target' => $kr->target, 'current' => $kr->current, 'unit' => $kr->unit, 'value' => $value, 'progress' => $progress];
        })->values();
        $withProgress = $krs->whereNotNull('progress');

        return [
            'id' => $o->id,
            'title' => $o->title,
            'description' => $o->description,
            'period' => $o->period,
            'owner' => $o->owner?->only(['id', 'name']),
            'progress' => $withProgress->isEmpty() ? null : (int) round($withProgress->avg('progress')),
            'key_results' => $krs,
            'projects' => $linked->map(fn (Project $p) => ['key' => $p->key, 'name' => $p->name])->values(),
        ];
    }

    private function pct(int $part, int $total): ?float
    {
        return $total === 0 ? null : round(100 * $part / $total, 1);
    }

    /** Usuarios de la organización actual (para elegir responsable). @return list<array{id: int, name: string}> */
    public static function people(): array
    {
        return User::withoutPlatformAdmins()->whereIn('id', Membership::where('status', 'activa')->select('user_id'))->orderBy('name')->get(['id', 'name'])->map(fn (User $u) => ['id' => $u->id, 'name' => $u->name])->all();
    }
}

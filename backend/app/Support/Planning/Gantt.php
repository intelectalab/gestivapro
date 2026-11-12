<?php

namespace App\Support\Planning;

use App\Models\GanttBaseline;
use App\Models\GanttBaselineItem;
use App\Models\Issue;
use App\Models\IssueDependency;
use App\Models\Project;
use App\Models\Sprint;
use App\Models\User;
use App\Models\Version;
use App\Support\Projects\Activities;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * S32 y S33 · Cronograma (kit 1.8, GAN-01 a GAN-06). Las fechas siguen en las incidencias (DT-12); aquí se calculan
 * días hábiles, resúmenes, hitos, conflictos, ruta crítica, línea base y la reprogramación en cadena.
 *
 * Toda escritura de fechas pasa por save(): exige la versión de la fila (RN-134) y deja la actividad.
 */
class Gantt
{
    public const LINK_TYPES = ['FS', 'SS', 'FF', 'SF'];

    public const MAX_TASKS = 2000;

    /** @var array<string, string> */
    public const LINK_NAMES = ['FS' => 'fin → inicio', 'SS' => 'inicio → inicio', 'FF' => 'fin → fin', 'SF' => 'inicio → fin'];

    /**
     * Todo lo que necesita la pantalla del cronograma.
     *
     * @return array<string, mixed>
     */
    public function load(Project $project, ?int $baselineId = null, ?int $versionId = null): array
    {
        $issues = Issue::with(['status:id,name,category', 'assignee:id,name', 'type:id,key,name,color'])->where('project_id', $project->id)->orderBy('rank')->limit(self::MAX_TASKS)->get();
        $calendar = WorkCalendar::forProject($project);
        $model = $this->model($project, $issues, $calendar);
        /** @var WorkdayIndex $idx */
        $idx = $model['index'];
        $tasks = $model['tasks'];

        // Ruta crítica contra la entrega elegida (S33-3) o contra el fin de la última tarea.
        $version = $versionId ? Version::where('project_id', $project->id)->find($versionId) : null;
        $projectEnd = $version?->release_on ? $idx->endExclusive(CarbonImmutable::parse($version->release_on)) : null;
        $critical = $tasks === [] ? [] : GanttEngine::critical($tasks, $model['deps'], $projectEnd, min(array_column($tasks, 'start')));

        $baseline = $baselineId ? GanttBaseline::where('project_id', $project->id)->find($baselineId) : null;
        $base = $baseline ? GanttBaselineItem::where('baseline_id', $baseline->id)->get()->keyBy('issue_id') : collect();

        $children = $issues->whereNotNull('parent_id')->groupBy('parent_id');
        $rows = [];
        $undated = [];
        foreach ($issues as $i) {
            $row = $this->row($project, $i, $model, $critical, $children);
            if ($baseline) {
                $b = $base[$i->id] ?? null;
                $row['baseline'] = $b ? ['start_on' => $b->start_on?->toDateString(), 'due_on' => $b->due_on?->toDateString(), 'deviation' => ($b->due_on && $i->due_on) ? $this->deviation($idx, CarbonImmutable::parse($b->due_on), CarbonImmutable::parse($i->due_on)) : null] : 'nueva';
            }
            if ($row['start_on'] && $row['due_on']) {
                $rows[] = $row;
            } elseif (! $row['done']) {
                $undated[] = $row;
            }
        }

        $dated = array_filter($rows, fn ($r) => $r['start_on']);
        $from = $dated ? CarbonImmutable::parse(min(array_column($dated, 'start_on')))->subDays(14) : CarbonImmutable::today()->subDays(14);
        $to = $dated ? CarbonImmutable::parse(max(array_column($dated, 'due_on')))->addDays(60) : CarbonImmutable::today()->addDays(90);
        if ($to->diffInDays($from, true) > 1100) {
            $to = $from->addDays(1100);
        }

        $endIdx = $tasks === [] ? null : max(array_map(fn ($c) => $c['ef'], $critical));

        return [
            'issues' => $rows,
            'undated' => $undated,
            'dependencies' => $model['links'],
            'sprints' => Sprint::where('project_id', $project->id)->orderBy('starts_on')->get(['id', 'name', 'starts_on', 'ends_on', 'status'])->map(fn (Sprint $s) => ['id' => $s->id, 'name' => $s->name, 'start_on' => $s->starts_on?->toDateString(), 'end_on' => $s->ends_on?->toDateString(), 'status' => $s->status])->values(),
            'versions' => Version::where('project_id', $project->id)->where('status', '!=', 'cancelada')->orderBy('release_on')->get(['id', 'name', 'release_on', 'status'])->map(fn (Version $v) => ['id' => $v->id, 'name' => $v->name, 'release_on' => $v->release_on?->toDateString(), 'status' => $v->status])->values(),
            'calendar' => ['workdays' => $calendar->workdays(), 'holidays' => $calendar->holidaysBetween($from, $to), 'from' => $from->toDateString(), 'to' => $to->toDateString()],
            'critical' => [
                'version_id' => $version?->id,
                'project_end' => $version?->release_on?->toDateString() ?? ($endIdx !== null ? $idx->date(max(0, $endIdx - 1))->toDateString() : null),
                'planned_end' => $endIdx !== null ? $idx->date(max(0, $endIdx - 1))->toDateString() : null,
                'late_by' => ($projectEnd !== null && $endIdx !== null && $endIdx > $projectEnd) ? $endIdx - $projectEnd : 0,
                'undated' => count($undated),
            ],
            'baseline' => $baseline ? ['id' => $baseline->id, 'name' => $baseline->name, 'removed' => $base->filter(fn ($b) => ! $issues->contains('id', $b->issue_id))->map(fn ($b) => ['issue_id' => $b->issue_id, 'title' => $b->title, 'start_on' => $b->start_on?->toDateString(), 'due_on' => $b->due_on?->toDateString()])->values()] : null,
            'baselines' => GanttBaseline::where('project_id', $project->id)->orderByDesc('id')->get(['id', 'name', 'version_id', 'created_at'])->map(fn ($b) => ['id' => $b->id, 'name' => $b->name, 'version_id' => $b->version_id, 'created_at' => $b->created_at?->toIso8601String()])->values(),
            'reschedule' => $project->gantt_reschedule ?? 'avisar',
            'truncated' => $issues->count() >= self::MAX_TASKS,
        ];
    }

    /**
     * Modelo de cálculo: tareas hoja con fecha en índices de días hábiles, dependencias y flechas.
     *
     * @param  Collection<int, Issue>  $issues
     * @return array{index: WorkdayIndex, tasks: array<int, array{start: int, dur: int, fixed: bool}>, deps: list<array{from: int, to: int, type: string, lag: int}>, links: list<array<string, mixed>>, summaries: array<int, true>}
     */
    public function model(Project $project, Collection $issues, WorkCalendar $calendar): array
    {
        $parents = $issues->whereNotNull('parent_id')->pluck('parent_id')->flip()->map(fn () => true)->all();
        $dated = $issues->filter(fn (Issue $i) => $i->start_on && $i->due_on);
        $origin = $dated->isEmpty() ? CarbonImmutable::today() : CarbonImmutable::parse($dated->min('start_on'));
        $to = $dated->isEmpty() ? $origin->addDays(60) : CarbonImmutable::parse($dated->max('due_on'))->addDays(30);
        $idx = new WorkdayIndex($calendar, $origin, $to);

        $tasks = [];
        foreach ($dated as $i) {
            if (isset($parents[$i->id])) {
                continue; // RN-135: los resúmenes no entran al cálculo
            }
            $tasks[$i->id] = $this->span($idx, $i);
        }
        $deps = [];
        $links = [];
        $byId = $issues->keyBy('id');
        foreach (IssueDependency::where('project_id', $project->id)->get() as $d) {
            if (! isset($byId[$d->blocker_id], $byId[$d->blocked_id])) {
                continue;
            }
            $type = in_array($d->link_type, self::LINK_TYPES, true) ? $d->link_type : 'FS';
            $lag = (int) $d->lag_days;
            $conflict = false;
            if (isset($tasks[$d->blocker_id], $tasks[$d->blocked_id])) {
                $deps[] = ['from' => $d->blocker_id, 'to' => $d->blocked_id, 'type' => $type, 'lag' => $lag];
                $p = $tasks[$d->blocker_id];
                $s = $tasks[$d->blocked_id];
                $conflict = $byId[$d->blocker_id]->status?->category !== 'terminado' && $s['start'] < GanttEngine::minStart($type, $lag, $p['start'], $p['dur'], $s['dur']);
            }
            $links[] = ['id' => $d->id, 'from' => $d->blocker_id, 'to' => $d->blocked_id, 'type' => $type, 'lag' => $lag, 'conflict' => $conflict];
        }

        return ['index' => $idx, 'tasks' => $tasks, 'deps' => $deps, 'links' => $links, 'summaries' => $parents];
    }

    /** @return array{start: int, dur: int, fixed: bool} */
    private function span(WorkdayIndex $idx, Issue $i): array
    {
        $start = $idx->start(CarbonImmutable::parse($i->start_on));
        $dur = $i->is_milestone ? 0 : max(1, $idx->endExclusive(CarbonImmutable::parse($i->due_on)) - $start);

        return ['start' => $start, 'dur' => $dur, 'fixed' => (bool) $i->date_locked || $i->status?->category === 'terminado'];
    }

    /**
     * @param  array<string, mixed>  $model
     * @param  array<int, array<string, mixed>>  $critical
     * @param  Collection<int, Collection<int, Issue>>  $children
     * @return array<string, mixed>
     */
    private function row(Project $project, Issue $i, array $model, array $critical, Collection $children): array
    {
        $done = $i->status?->category === 'terminado';
        $isSummary = isset($model['summaries'][$i->id]);
        $start = $i->start_on;
        $due = $i->due_on;
        $kids = $isSummary ? $this->descendants($i->id, $children) : collect();
        if ($isSummary) {
            // RN-135: el resumen va del primer inicio al último fin de sus subtareas con fechas.
            $datedKids = $kids->filter(fn (Issue $k) => $k->start_on && $k->due_on);
            if ($datedKids->isNotEmpty()) {
                $start = $datedKids->min('start_on');
                $due = $datedKids->max('due_on');
            }
        }
        $c = $critical[$i->id] ?? null;
        $isCritical = $c ? $c['critical'] : ($isSummary && $kids->contains(fn (Issue $k) => ($critical[$k->id]['critical'] ?? false)));
        $progress = $i->progress ?? ($done ? 100 : ($isSummary && $kids->isNotEmpty() ? (int) round(100 * $kids->filter(fn (Issue $k) => $k->status?->category === 'terminado')->count() / $kids->count()) : $this->criteriaProgress($i)));
        /** @var WorkdayIndex $idx */
        $idx = $model['index'];
        $workdays = ($start && $due && ! $i->is_milestone) ? max(0, $idx->endExclusive(CarbonImmutable::parse($due)) - $idx->start(CarbonImmutable::parse($start))) : 0;
        $calendarOk = true;
        if ($start && ! $isSummary) {
            $s = CarbonImmutable::parse($start);
            $calendarOk = $idx->date($idx->start($s))->isSameDay($s);
        }

        return [
            'id' => $i->id,
            'number' => $i->number,
            'key' => $project->key.'-'.$i->number,
            'title' => $i->title,
            'parent_id' => $i->parent_id,
            'start_on' => $start ? CarbonImmutable::parse($start)->toDateString() : null,
            'due_on' => $due ? CarbonImmutable::parse($due)->toDateString() : null,
            'workdays' => $workdays,
            'done' => $done,
            'status' => $i->status?->name,
            'assignee' => $i->assignee?->name,
            'assignee_id' => $i->assignee_id,
            'priority' => $i->priority,
            'sprint_id' => $i->sprint_id,
            'version_id' => $i->version_id,
            'type' => $i->type?->only(['key', 'name', 'color']),
            'row_version' => (int) $i->row_version,
            'summary' => $isSummary,
            'milestone' => (bool) $i->is_milestone,
            'locked' => (bool) $i->date_locked,
            'progress' => $progress,
            'late' => ! $done && $due && CarbonImmutable::parse($due)->lt(CarbonImmutable::today()),
            'critical' => (bool) $isCritical,
            'slack' => $c['slack'] ?? null,
            'nonworking' => ! $calendarOk, // S32-4: empieza en un día no hábil (se avisa, no se corrige solo)
        ];
    }

    /** @return Collection<int, Issue> */
    private function descendants(int $id, Collection $children): Collection
    {
        $out = collect();
        foreach ($children[$id] ?? [] as $k) {
            $out->push($k);
            $out = $out->merge($this->descendants($k->id, $children));
        }

        return $out;
    }

    private function criteriaProgress(Issue $i): int
    {
        $c = collect($i->acceptance_criteria ?? []);

        return $c->isEmpty() ? 0 : (int) round(100 * $c->where('done', true)->count() / $c->count());
    }

    /** Desviación en días hábiles del fin actual contra la línea base (positivo = retraso). */
    private function deviation(WorkdayIndex $idx, CarbonImmutable $base, CarbonImmutable $now): int
    {
        return $idx->endExclusive($now) - $idx->endExclusive($base);
    }

    /**
     * RN-133: qué pasaría al mover la tarea. No guarda nada.
     *
     * @return array{start_on: string, due_on: string, moves: list<array<string, mixed>>, conflicts: list<array<string, mixed>>}
     */
    public function preview(Project $project, Issue $issue, string $startOn, string $dueOn): array
    {
        $issues = Issue::with('status:id,category')->where('project_id', $project->id)->limit(self::MAX_TASKS)->get();
        $calendar = WorkCalendar::forProject($project);
        $model = $this->model($project, $issues, $calendar);
        if (isset($model['summaries'][$issue->id])) {
            throw new RuntimeException("{$project->key}-{$issue->number} es un resumen: sus fechas salen de sus subtareas. Mueve las subtareas.");
        }
        if ($dueOn < $startOn) {
            throw new RuntimeException('La fecha de fin no puede ser anterior a la de inicio.');
        }
        /** @var WorkdayIndex $idx */
        $idx = $model['index'];
        $tasks = $model['tasks'];
        $tasks[$issue->id] = ['start' => $idx->start($startOn), 'dur' => $issue->is_milestone ? 0 : max(1, $idx->endExclusive($dueOn) - $idx->start($startOn)), 'fixed' => false];
        $result = GanttEngine::reschedule($tasks, $model['deps'], [$issue->id]);
        $byId = $issues->keyBy('id');
        $moves = [];
        foreach ($result['starts'] as $id => $start) {
            $t = $byId[$id];
            $moves[] = ['id' => $id, 'key' => $project->key.'-'.$t->number, 'title' => $t->title, 'row_version' => (int) $t->row_version, 'from' => [$t->start_on?->toDateString(), $t->due_on?->toDateString()], 'to' => [$idx->date($start)->toDateString(), $idx->endDate($start, $tasks[$id]['dur'])->toDateString()]];
        }
        $conflicts = array_map(fn ($id) => ['id' => $id, 'key' => $project->key.'-'.$byId[$id]->number, 'title' => $byId[$id]->title, 'reason' => $byId[$id]->status?->category === 'terminado' ? 'terminada' : 'fecha fijada'], $result['conflicts']);

        return ['start_on' => $startOn, 'due_on' => $dueOn, 'moves' => $moves, 'conflicts' => $conflicts];
    }

    /**
     * Mueve una tarea (y, si corresponde, sus sucesoras) en una transacción, comprobando la versión de cada fila.
     *
     * @return array{moved: list<array<string, mixed>>, pending: list<array<string, mixed>>, conflicts: list<array<string, mixed>>, undo: list<array<string, mixed>>}
     *
     * @throws GanttConflict si otra persona cambió alguna de las tareas
     */
    public function move(Project $project, Issue $issue, string $startOn, string $dueOn, ?int $rowVersion, bool $cascade, User $actor): array
    {
        $preview = $this->preview($project, $issue, $startOn, $dueOn);
        if ($issue->is_milestone) {
            $dueOn = $startOn;
        }
        $changes = [['id' => $issue->id, 'row_version' => $rowVersion, 'start_on' => $startOn, 'due_on' => $dueOn]];
        if ($cascade) {
            foreach ($preview['moves'] as $m) {
                $changes[] = ['id' => $m['id'], 'row_version' => $m['row_version'], 'start_on' => $m['to'][0], 'due_on' => $m['to'][1]];
            }
        }
        $undo = $this->save($project, $changes, $actor, "Movió {$project->key}-{$issue->number} en el cronograma".(count($changes) > 1 ? ' y '.(count($changes) - 1).' sucesora(s)' : ''));

        return ['moved' => $cascade ? $preview['moves'] : [], 'pending' => $cascade ? [] : $preview['moves'], 'conflicts' => $preview['conflicts'], 'undo' => $undo];
    }

    /**
     * RN-134: guarda fechas de varias tareas a la vez. Si alguna cambió desde que se leyó (versión distinta), no guarda
     * ninguna. Devuelve lo necesario para deshacer.
     *
     * @param  list<array{id: int, row_version: ?int, start_on: ?string, due_on: ?string}>  $changes
     * @return list<array{id: int, row_version: int, start_on: ?string, due_on: ?string}>
     */
    public function save(Project $project, array $changes, User $actor, string $summary): array
    {
        return DB::transaction(function () use ($project, $changes, $actor, $summary) {
            $undo = [];
            $issues = Issue::where('project_id', $project->id)->whereIn('id', array_column($changes, 'id'))->lockForUpdate()->get()->keyBy('id');
            foreach ($changes as $c) {
                $i = $issues[$c['id']] ?? null;
                if (! $i) {
                    throw new RuntimeException('Una de las tareas ya no existe.');
                }
                if ($c['row_version'] !== null && (int) $i->row_version !== (int) $c['row_version']) {
                    throw new GanttConflict("Otra persona cambió las fechas de {$project->key}-{$i->number} mientras la mirabas. Vuelve a cargar el cronograma.");
                }
            }
            foreach ($changes as $c) {
                $i = $issues[$c['id']];
                $before = ['start_on' => $i->start_on?->toDateString(), 'due_on' => $i->due_on?->toDateString()];
                $i->forceFill(['start_on' => $c['start_on'], 'due_on' => $c['due_on']])->save();
                $undo[] = ['id' => $i->id, 'row_version' => (int) $i->row_version] + $before;
            }
            Activities::log($project, count($changes) === 1 ? $issues[$changes[0]['id']] : null, 'gantt.move', $summary, ['by' => $actor->id, 'count' => count($changes)]);

            return $undo;
        });
    }

    /**
     * RN-132: valida y crea una dependencia con tipo y desfase.
     */
    public function link(Project $project, Issue $from, Issue $to, string $type, int $lag, User $actor): IssueDependency
    {
        $this->validateLink($project, $from, $to);
        if (IssueDependency::where('blocker_id', $from->id)->where('blocked_id', $to->id)->exists()) {
            throw new RuntimeException("Ya existe una dependencia de {$project->key}-{$from->number} a {$project->key}-{$to->number}.");
        }
        $deps = IssueDependency::where('project_id', $project->id)->get(['blocker_id', 'blocked_id'])->map(fn ($d) => ['from' => $d->blocker_id, 'to' => $d->blocked_id])->all();
        $path = GanttEngine::cyclePath($deps, $from->id, $to->id);
        if ($path !== null) {
            $names = Issue::whereIn('id', $path)->pluck('title', 'id');
            throw new RuntimeException('Crearía un ciclo: '.implode(' → ', array_map(fn ($id) => $names[$id] ?? "#{$id}", $path)).'.');
        }
        $dep = IssueDependency::create(['project_id' => $project->id, 'blocker_id' => $from->id, 'blocked_id' => $to->id, 'created_by' => $actor->id]);
        $dep->forceFill(['link_type' => $type, 'lag_days' => $lag])->save();
        Activities::log($project, $to, 'issue.dependency', "{$project->key}-{$from->number} → {$project->key}-{$to->number} ({$type}".($lag ? sprintf(' %+d', $lag) : '').')');

        return $dep;
    }

    private function validateLink(Project $project, Issue $from, Issue $to): void
    {
        if ($from->id === $to->id) {
            throw new RuntimeException('Una tarea no puede depender de sí misma.');
        }
        if ($from->project_id !== $project->id || $to->project_id !== $project->id) {
            throw new RuntimeException('Las dos tareas deben ser del mismo proyecto.');
        }
        // Un resumen no puede depender de sus propias subtareas (ni al revés).
        foreach ([[$from, $to], [$to, $from]] as [$a, $b]) {
            for ($p = $b->parent_id, $n = 0; $p && $n < 20; $n++) {
                if ($p === $a->id) {
                    throw new RuntimeException('Un resumen no puede depender de sus propias subtareas.');
                }
                $p = Issue::where('id', $p)->value('parent_id');
            }
        }
    }

    /** RN-136: guarda una línea base con todas las tareas del proyecto. */
    public function baseline(Project $project, string $name, ?int $versionId, User $actor): GanttBaseline
    {
        return DB::transaction(function () use ($project, $name, $versionId, $actor) {
            $b = GanttBaseline::create(['project_id' => $project->id, 'name' => $name, 'version_id' => $versionId, 'created_by' => $actor->id]);
            Issue::where('project_id', $project->id)->orderBy('id')->limit(self::MAX_TASKS)->get(['id', 'title', 'start_on', 'due_on'])->chunk(500)->each(function ($chunk) use ($b) {
                GanttBaselineItem::insert($chunk->map(fn (Issue $i) => ['org_id' => $b->org_id, 'baseline_id' => $b->id, 'issue_id' => $i->id, 'title' => mb_substr($i->title, 0, 255), 'start_on' => $i->start_on?->toDateString(), 'due_on' => $i->due_on?->toDateString()])->all());
            });
            Activities::log($project, null, 'gantt.baseline', "Guardó la línea base «{$name}»");

            return $b;
        });
    }

    /**
     * RN-138: filas para exportar (CSV y Excel).
     *
     * @return array{title: string, columns: list<string>, rows: list<list<mixed>>}
     */
    public function export(Project $project, ?int $baselineId = null): array
    {
        $data = $this->load($project, $baselineId);
        $byId = collect([...$data['issues'], ...$data['undated']])->keyBy('id');
        $preds = collect($data['dependencies'])->groupBy('to');
        $rows = [];
        foreach ([...$data['issues'], ...$data['undated']] as $r) {
            $parent = $r['parent_id'] ? ($byId[$r['parent_id']]['key'] ?? '') : '';
            $rows[] = [
                $r['key'], $r['title'], $parent, (string) ($r['assignee'] ?? ''), (string) ($r['start_on'] ?? 'Sin fechas'), (string) ($r['due_on'] ?? ''), $r['workdays'], $r['progress'],
                ($preds[$r['id']] ?? collect())->map(fn ($d) => ($byId[$d['from']]['key'] ?? '?').' '.$d['type'].($d['lag'] ? sprintf('%+d', $d['lag']) : ''))->implode(', '),
                $r['slack'] ?? '', $r['critical'] ? 'Sí' : 'No', is_array($r['baseline'] ?? null) ? ($r['baseline']['deviation'] ?? '') : (($r['baseline'] ?? null) === 'nueva' ? 'Nueva' : ''),
            ];
        }

        return ['title' => "Cronograma {$project->key}", 'columns' => ['Clave', 'Tarea', 'Fase (tarea madre)', 'Responsable', 'Inicio', 'Fin', 'Días hábiles', 'Avance %', 'Predecesoras', 'Holgura', 'Crítica', 'Desviación'], 'rows' => $rows];
    }
}

<?php

namespace App\Support\Planning;

use App\Models\Finding;
use App\Models\Issue;
use App\Models\IssueDependency;
use App\Models\Project;
use App\Models\User;
use App\Support\Delivery\Standard;
use App\Support\Projects\Activities;
use Illuminate\Support\Collection;
use RuntimeException;

/**
 * Dependencias entre incidencias (S6-2): «A bloquea a B». Avisan, no bloquean (salvo que el proyecto
 * active «Impedir cerrar una incidencia bloqueada»). No se permiten ciclos ni dependencias entre proyectos.
 */
class Dependencies
{
    public function add(Project $project, Issue $blocker, Issue $blocked, User $actor): IssueDependency
    {
        if ($blocker->id === $blocked->id) {
            throw new RuntimeException('Una incidencia no puede bloquearse a sí misma.');
        }
        if (IssueDependency::where('blocker_id', $blocker->id)->where('blocked_id', $blocked->id)->exists()) {
            throw new RuntimeException("{$blocker->key()} ya bloquea a {$blocked->key()}.");
        }
        if ($this->reaches($blocked->id, $blocker->id)) {
            throw new RuntimeException("No se puede: {$blocked->key()} ya bloquea (directa o indirectamente) a {$blocker->key()} y se formaría un círculo.");
        }
        $dep = IssueDependency::create(['project_id' => $project->id, 'blocker_id' => $blocker->id, 'blocked_id' => $blocked->id, 'created_by' => $actor->id]);
        Activities::log($project, $blocked, 'issue.dependency', "{$blocker->key()} bloquea a {$blocked->key()}");

        return $dep;
    }

    /** ¿Desde «from» se llega a «to» siguiendo «bloquea a»? */
    private function reaches(int $from, int $to): bool
    {
        $seen = [];
        $queue = [$from];
        while ($queue) {
            $id = array_shift($queue);
            if ($id === $to) {
                return true;
            }
            if (isset($seen[$id])) {
                continue;
            }
            $seen[$id] = true;
            array_push($queue, ...IssueDependency::where('blocker_id', $id)->pluck('blocked_id')->all());
        }

        return false;
    }

    /** @return Collection<int, Issue> incidencias abiertas que bloquean a esta */
    public static function openBlockers(Issue $issue): Collection
    {
        return Issue::with('project:id,key')->whereIn('id', IssueDependency::where('blocked_id', $issue->id)->select('blocker_id'))
            ->whereHas('status', fn ($q) => $q->where('category', '!=', 'terminado'))->get();
    }

    /**
     * Para la ficha: las que la bloquean («blocked») o las que bloquea («blocker»).
     *
     * @return list<array<string, mixed>>
     */
    public static function forIssue(Issue $issue, string $side): array
    {
        $other = $side === 'blocked' ? 'blocker_id' : 'blocked_id';
        $mine = $side === 'blocked' ? 'blocked_id' : 'blocker_id';
        $deps = IssueDependency::where($mine, $issue->id)->get()->keyBy($other);

        return Issue::with(['status:id,name,category', 'project:id,key'])->whereIn('id', $deps->keys())->orderBy('number')->get()
            ->map(fn (Issue $i) => ['dependency_id' => $deps[$i->id]->id, 'number' => $i->number, 'key' => $i->key(), 'title' => $i->title, 'status' => $i->status?->name, 'done' => $i->status?->category === 'terminado'])->values()->all();
    }

    /**
     * Pantalla Dependencias: todas las del proyecto, con aviso si la bloqueada empieza antes de que
     * termine la que bloquea, y la cadena hasta la entrega (incidencia → hallazgo → punto → versión).
     *
     * @return array<string, mixed>
     */
    public function overview(Project $project): array
    {
        $deps = IssueDependency::where('project_id', $project->id)->orderBy('id')->get();
        $issues = Issue::with('status:id,name,category')->where('project_id', $project->id)->whereIn('id', $deps->pluck('blocker_id')->merge($deps->pluck('blocked_id'))->unique())->get()->keyBy('id');
        $row = fn (Issue $i) => ['number' => $i->number, 'key' => $project->key.'-'.$i->number, 'title' => $i->title, 'status' => $i->status?->name, 'done' => $i->status?->category === 'terminado', 'start_on' => $i->start_on?->toDateString(), 'due_on' => $i->due_on?->toDateString()];

        $links = $deps->filter(fn ($d) => isset($issues[$d->blocker_id], $issues[$d->blocked_id]))->map(function (IssueDependency $d) use ($issues, $row, $project) {
            $a = $issues[$d->blocker_id];
            $b = $issues[$d->blocked_id];
            $late = $a->status?->category !== 'terminado' && $a->due_on && $b->start_on && $b->start_on->lt($a->due_on);

            return ['id' => $d->id, 'blocker' => $row($a), 'blocked' => $row($b), 'conflict' => $late, 'conflict_text' => $late ? "{$project->key}-{$b->number} empieza el {$b->start_on->format('d/m')}, antes de que termine {$project->key}-{$a->number} ({$a->due_on->format('d/m')})" : null];
        })->values();

        // Cadena de la entrega: incidencias vinculadas a hallazgos abiertos que hacen fallar un punto del Estándar.
        $chain = [];
        if ($project->apply_delivery_standard) {
            $eval = app(Standard::class)->evaluate($project);
            $findingPoints = [];
            foreach ($eval['items'] as $item) {
                foreach ($item['findings'] as $fid) {
                    $findingPoints[$fid][] = $item['code'];
                }
            }
            $findings = Finding::with('issue.status:id,name,category')->whereIn('id', array_keys($findingPoints))->whereNotNull('issue_id')->get();
            foreach ($findings as $f) {
                if (! $f->issue) {
                    continue;
                }
                $chain[] = ['issue' => $row($f->issue), 'finding' => ['id' => $f->id, 'title' => $f->title], 'points' => array_values(array_unique($findingPoints[$f->id])), 'version' => $eval['version']['name'] ?? null];
            }
        }

        return ['links' => $links, 'chain' => $chain, 'version' => $eval['version'] ?? null, 'block_closing_blocked' => (bool) $project->block_closing_blocked];
    }
}

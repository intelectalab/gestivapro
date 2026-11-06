<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\DocPage;
use App\Models\Finding;
use App\Models\Issue;
use App\Models\IssueComment;
use App\Models\Membership;
use App\Models\Project;
use App\Models\ProjectFile;
use App\Models\SavedFilter;
use App\Models\User;
use App\Models\WorkflowState;
use App\Support\Projects\ProjectAccess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;

/**
 * Búsqueda global (Ctrl K) y Filtros (S7b-5). Con la búsqueda de PostgreSQL, sin tildes ni mayúsculas
 * (se comparan los textos sin acentos), sin instalar un buscador aparte. Solo devuelve lo que la persona
 * puede ver: proyectos visibles; hallazgos solo con «Ver seguridad»; archivos de auditoría igual.
 */
class SearchController extends Controller
{
    private const PER_TYPE = 8;

    private const FROM = 'áéíóúüñàèìòùÁÉÍÓÚÜÑ';

    private const TO = 'aeiouunaeiouAEIOUUN';

    public function __construct(private readonly ProjectAccess $projects) {}

    public function search(Request $request): JsonResponse
    {
        $q = trim((string) $request->validate(['q' => ['required', 'string', 'min:2', 'max:100']])['q']);
        $user = $request->user();
        $visible = $this->projects->visibleQuery($user)->get()->keyBy('id');
        $ids = $visible->keys();
        $sec = $visible->filter(fn (Project $p) => $this->projects->can($user, $p, 'sec_view'))->keys();
        $like = '%'.str_replace(['%', '_'], ['\%', '\_'], $this->plain($q)).'%';
        $key = fn ($pid) => $visible[$pid]->key ?? '';
        $results = [];

        foreach ($visible->filter(fn (Project $p) => str_contains($this->plain($p->name.' '.$p->key), $this->plain($q)))->take(self::PER_TYPE) as $p) {
            $results[] = ['type' => 'proyecto', 'title' => $p->name, 'subtitle' => $p->key, 'link' => "/proyectos/{$p->key}/resumen"];
        }
        $issueQuery = Issue::whereIn('project_id', $ids)->where(fn (Builder $w) => $this->match($w, 'title', $like));
        if (preg_match('/^([A-Za-z]{2,10})-(\d+)$/', $q, $m) === 1) {
            $pid = $visible->firstWhere('key', strtoupper($m[1]))?->id;
            $issueQuery = Issue::whereIn('project_id', $ids)->where(fn (Builder $w) => $this->match($w, 'title', $like)->orWhere(fn ($x) => $x->where('project_id', $pid)->where('number', (int) $m[2])));
        }
        foreach ($issueQuery->orderByDesc('id')->limit(self::PER_TYPE)->get() as $i) {
            $results[] = ['type' => 'incidencia', 'title' => $key($i->project_id).'-'.$i->number.' · '.$i->title, 'subtitle' => $visible[$i->project_id]->name, 'link' => "/proyectos/{$key($i->project_id)}/incidencias/{$i->number}"];
        }
        if ($sec->isNotEmpty()) {
            foreach (Finding::whereIn('project_id', $sec)->where(fn (Builder $w) => $this->match($w, 'title', $like)->orWhere('cve', 'ilike', $like)->orWhere('file', 'ilike', $like))->orderByDesc('id')->limit(self::PER_TYPE)->get() as $f) {
                $results[] = ['type' => 'hallazgo', 'title' => $f->title, 'subtitle' => $visible[$f->project_id]->name, 'link' => "/proyectos/{$key($f->project_id)}/seguridad/hallazgos/{$f->id}"];
            }
        }
        foreach (DocPage::whereIn('project_id', $ids)->where(fn (Builder $w) => $this->match($w, 'title', $like)->orWhere(fn ($x) => $this->match($x, 'body', $like)))->limit(self::PER_TYPE)->get() as $d) {
            $results[] = ['type' => 'documento', 'title' => $d->title, 'subtitle' => $visible[$d->project_id]->name, 'link' => "/proyectos/{$key($d->project_id)}/documentacion/{$d->id}"];
        }
        $files = ProjectFile::whereIn('project_id', $ids)->where(fn (Builder $w) => $this->match($w, 'name', $like));
        $files->where(fn (Builder $w) => $w->whereIn('project_id', $sec)->orWhere(fn ($x) => $x->where('category', '!=', 'auditoria')->whereNull('finding_id')));
        foreach ($files->limit(self::PER_TYPE)->get() as $f) {
            $results[] = ['type' => 'archivo', 'title' => $f->name, 'subtitle' => $visible[$f->project_id]->name, 'link' => "/proyectos/{$key($f->project_id)}/archivos"];
        }
        foreach (User::withoutPlatformAdmins()->whereIn('id', Membership::where('status', 'activa')->select('user_id'))->where(fn (Builder $w) => $this->match($w, 'name', $like))->limit(self::PER_TYPE)->get(['id', 'name']) as $u) {
            $results[] = ['type' => 'persona', 'title' => $u->name, 'subtitle' => '', 'link' => "/personas/{$u->id}"];
        }
        $comments = IssueComment::with('issue:id,project_id,number')->whereHas('issue', fn ($w) => $w->whereIn('project_id', $ids))->where(fn (Builder $w) => $this->match($w, 'body', $like))->orderByDesc('id')->limit(self::PER_TYPE)->get();
        foreach ($comments as $c) {
            $results[] = ['type' => 'comentario', 'title' => '«'.mb_strimwidth(preg_replace(['/@\[([^\]]{1,80})\]\(user:\d+\)/u', '/\s+/'], ['@$1', ' '], $c->body), 0, 120, '…').'»', 'subtitle' => $key($c->issue->project_id).'-'.$c->issue->number, 'link' => "/proyectos/{$key($c->issue->project_id)}/incidencias/{$c->issue->number}"];
        }

        return response()->json(['data' => ['q' => $q, 'results' => $results]]);
    }

    /** Filtros: búsqueda avanzada de incidencias en todos los proyectos visibles. */
    public function issues(Request $request): JsonResponse
    {
        $f = $this->filterRules($request);
        $user = $request->user();
        $visible = $this->projects->visibleQuery($user)->get()->keyBy('id');
        $query = Issue::with(['status:id,name,category', 'assignee:id,name'])->whereIn('project_id', $visible->keys());
        $this->apply($query, $f, $user, $visible);
        $total = (clone $query)->count();
        $rows = $query->orderByRaw("case priority when 'critica' then 0 when 'alta' then 1 when 'media' then 2 else 3 end")->orderBy('due_on')->limit(500)->get();

        return response()->json(['data' => [
            'total' => $total,
            'rows' => $rows->map(fn (Issue $i) => ['key' => $visible[$i->project_id]->key.'-'.$i->number, 'project_key' => $visible[$i->project_id]->key, 'number' => $i->number, 'title' => $i->title, 'project' => $visible[$i->project_id]->name, 'priority' => $i->priority, 'status' => $i->status?->name, 'done' => $i->status?->category === 'terminado', 'assignee' => $i->assignee?->name, 'due_on' => $i->due_on?->toDateString()])->values(),
            'projects' => $visible->map(fn (Project $p) => ['key' => $p->key, 'name' => $p->name])->values(),
            'saved' => SavedFilter::where(fn ($w) => $w->where('user_id', $user->id)->orWhere('shared', true))->orderBy('name')->get()->map(fn (SavedFilter $s) => ['id' => $s->id, 'name' => $s->name, 'shared' => $s->shared, 'query' => $s->query, 'mine' => $s->user_id === $user->id])->values(),
        ]]);
    }

    public function storeFilter(Request $request): JsonResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'min:2', 'max:80'], 'shared' => ['boolean'], 'query' => ['required', 'array']]);
        $query = $this->filterRules(new Request($data['query']));
        if (SavedFilter::where('user_id', $request->user()->id)->count() >= 30) {
            return response()->json(['message' => 'Puedes guardar hasta 30 filtros.'], 422);
        }
        $filter = SavedFilter::create(['user_id' => $request->user()->id, 'name' => $data['name'], 'shared' => (bool) ($data['shared'] ?? false), 'query' => $query]);

        return response()->json(['data' => ['id' => $filter->id], 'message' => 'Filtro guardado.'], 201);
    }

    public function destroyFilter(Request $request, int $filter): JsonResponse
    {
        $deleted = SavedFilter::where('user_id', $request->user()->id)->whereKey($filter)->delete();

        return $deleted ? response()->json(['message' => 'Filtro quitado.']) : response()->json(['message' => 'Solo puedes quitar tus filtros.'], 404);
    }

    /** @return array<string, mixed> */
    private function filterRules(Request $request): array
    {
        return array_filter($request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'project' => ['nullable', 'string', 'max:10'],
            'priority' => ['nullable', Rule::in(['critica', 'alta', 'media', 'baja'])],
            'state' => ['nullable', Rule::in(['abiertas', 'terminadas', 'todas'])],
            'assignee' => ['nullable', Rule::in(['yo', 'nadie', 'todos'])],
            'due' => ['nullable', Rule::in(['vencidas', 'semana', 'todas'])],
        ]), fn ($v) => $v !== null && $v !== '');
    }

    private function apply(Builder $query, array $f, User $user, Collection $visible): void
    {
        if (! empty($f['q'])) {
            $like = '%'.str_replace(['%', '_'], ['\%', '\_'], $this->plain($f['q'])).'%';
            $query->where(fn (Builder $w) => $this->match($w, 'title', $like));
        }
        if (! empty($f['project'])) {
            $query->where('project_id', $visible->firstWhere('key', strtoupper($f['project']))?->id ?? 0);
        }
        if (! empty($f['priority'])) {
            $query->where('priority', $f['priority']);
        }
        $done = WorkflowState::where('category', 'terminado')->select('id');
        match ($f['state'] ?? 'abiertas') {
            'abiertas' => $query->whereNotIn('status_id', $done),
            'terminadas' => $query->whereIn('status_id', $done),
            default => null,
        };
        match ($f['assignee'] ?? 'todos') {
            'yo' => $query->where('assignee_id', $user->id),
            'nadie' => $query->whereNull('assignee_id'),
            default => null,
        };
        match ($f['due'] ?? 'todas') {
            'vencidas' => $query->whereDate('due_on', '<', today()),
            'semana' => $query->whereBetween('due_on', [today()->toDateString(), today()->endOfWeek()->toDateString()]),
            default => null,
        };
    }

    /** Compara sin tildes ni mayúsculas. */
    private function match(Builder $w, string $column, string $like): Builder
    {
        return $w->whereRaw("translate(lower({$column}), ?, ?) like ?", [mb_strtolower(self::FROM), mb_strtolower(self::TO), $like]);
    }

    private function plain(string $s): string
    {
        return strtr(mb_strtolower($s), array_combine(mb_str_split(mb_strtolower(self::FROM)), mb_str_split(mb_strtolower(self::TO))));
    }
}

<?php

namespace App\Http\Controllers\Api\Projects;

use App\Models\Activity;
use App\Models\Issue;
use App\Models\IssueCodeLink;
use App\Models\IssueComment;
use App\Models\IssueFollower;
use App\Models\Project;
use App\Models\ProjectMember;
use App\Models\TimeEntry;
use App\Models\Timer;
use App\Models\Version;
use App\Support\Notify\IssueEvents;
use App\Support\Planning\Dependencies;
use App\Support\Projects\Activities;
use App\Support\Projects\IssueService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Incidencias de un proyecto: lista, crear, ficha, editar, clonar, papelera, comentarios y actividad. */
class IssueController extends ProjectBaseController
{
    public function index(Request $request, Project $project): JsonResponse
    {
        $this->authorizeProject($project);
        $q = trim((string) $request->query('q', ''));

        $issues = Issue::where('project_id', $project->id)
            ->with(['assignee:id,name', 'labels:id,name,color', 'type:id,key,name,color', 'parent:id,number'])
            ->withCount('subtasks')
            ->when($request->query('sprint') === 'backlog', fn ($w) => $w->whereNull('sprint_id'))
            ->when(is_numeric($request->query('sprint')), fn ($w) => $w->where('sprint_id', (int) $request->query('sprint')))
            ->when($request->query('sprint') === 'activo', fn ($w) => $w->whereHas('sprint', fn ($s) => $s->where('status', 'activo')))
            ->when($request->query('subtasks') !== '1', fn ($w) => $w->whereNull('parent_id'))
            ->when(is_numeric($request->query('assignee')), fn ($w) => $w->where('assignee_id', (int) $request->query('assignee')))
            ->when($q !== '', fn ($w) => $w->where(fn ($x) => $x->where('title', 'ilike', '%'.addcslashes($q, '%_\\').'%')->orWhere('number', ctype_digit($q) ? (int) $q : -1)))
            ->orderBy('rank')->limit(1000)->get();

        $sprints = $project->usesSprints() ? $project->sprints()->where('status', '!=', 'cerrado')->get(['id', 'name', 'goal', 'status', 'starts_on', 'ends_on']) : collect();

        return response()->json(['data' => [
            'issues' => $issues->map(fn (Issue $i) => $this->row($project, $i))->values(),
            'sprints' => $sprints,
            'versions' => Version::where('project_id', $project->id)->whereIn('status', ['planificada', 'en_curso'])->orderBy('id')->get(['id', 'name', 'status']),
        ]]);
    }

    public function store(Request $request, Project $project, IssueService $service): JsonResponse
    {
        $this->authorizeProject($project, 'create');
        $data = $request->validate($this->rules(true));
        unset($data['row_version']);
        $issue = $service->create($project, $data, $request->user());

        return response()->json(['data' => ['number' => $issue->number, 'key' => $issue->key()], 'message' => "Incidencia {$issue->key()} creada."], 201);
    }

    public function show(Request $request, Project $project, int $number): JsonResponse
    {
        $this->authorizeProject($project);
        $issue = $this->findIssue($project, $number)->load(['assignee:id,name', 'reporter:id,name', 'labels:id,name,color', 'type:id,key,name,color', 'sprint:id,name', 'component:id,name', 'parent:id,number,title', 'subtasks.status:id,name,category', 'subtasks.assignee:id,name', 'comments.user:id,name', 'version:id,name', 'requirements:id,number,title', 'coveredBy:id,number,title']);
        $user = $request->user();
        $own = in_array($user->id, [$issue->assignee_id, $issue->reporter_id], true);
        $seesCode = $this->projects->can($user, $project, 'code_view');
        $links = $seesCode ? IssueCodeLink::with(['commit:id,sha,message,url', 'pullRequest:id,number,title,state,url'])->where('issue_id', $issue->id)->get() : collect();

        return response()->json(['data' => $this->row($project, $issue) + [
            'description' => $issue->description,
            'acceptance_criteria' => $issue->acceptance_criteria ?? [],
            'custom_values' => (object) ($issue->custom_values ?? []),
            'component_id' => $issue->component_id,
            'reporter' => $issue->reporter?->name,
            'sprint' => $issue->sprint?->name,
            'parent' => $issue->parent ? ['number' => $issue->parent->number, 'key' => $project->key.'-'.$issue->parent->number, 'title' => $issue->parent->title] : null,
            'approved_at' => $issue->approved_at?->toIso8601String(),
            'resolved_at' => $issue->resolved_at?->toIso8601String(),
            'created_at' => $issue->created_at?->toIso8601String(),
            'subtasks' => $issue->subtasks->map(fn (Issue $s) => ['number' => $s->number, 'key' => $project->key.'-'.$s->number, 'title' => $s->title, 'status' => $s->status->name, 'done' => $s->status->category === 'terminado', 'assignee' => $s->assignee?->name])->values(),
            'comments' => $issue->comments->map(fn (IssueComment $c) => ['id' => $c->id, 'user' => $c->user?->name, 'mine' => $c->user_id === $user->id, 'body' => $c->body, 'at' => $c->created_at?->toIso8601String(), 'edited' => $c->updated_at?->gt($c->created_at)])->values(),
            'activity' => Activity::with('user:id,name')->where('issue_id', $issue->id)->orderByDesc('id')->limit(50)->get()->map(fn (Activity $a) => ['at' => $a->created_at?->toIso8601String(), 'user' => $a->user?->name ?? 'Sistema', 'summary' => $a->summary])->values(),
            'can_edit' => $this->projects->can($user, $project, 'edit_all') || ($own && $this->projects->can($user, $project, 'create')),
            'version' => $issue->version?->only(['id', 'name']),
            'requirements' => $issue->requirements->map(fn (Issue $r) => ['id' => $r->id, 'key' => $project->key.'-'.$r->number, 'number' => $r->number, 'title' => $r->title])->values(),
            'covered_by' => $issue->coveredBy->map(fn (Issue $r) => ['key' => $project->key.'-'.$r->number, 'number' => $r->number, 'title' => $r->title])->values(),
            'requirement_options' => Issue::where('project_id', $project->id)->whereKeyNot($issue->id)->whereHas('type', fn ($q) => $q->where('key', 'requisito'))->orderBy('number')->get(['id', 'number', 'title'])->map(fn (Issue $r) => ['id' => $r->id, 'key' => $project->key.'-'.$r->number, 'title' => $r->title])->values(),
            'following' => IssueFollower::where('issue_id', $issue->id)->where('user_id', $user->id)->exists(),
            'followers' => IssueFollower::where('issue_id', $issue->id)->count(),
            'mentionable' => ProjectMember::withoutPlatformAdmins()->with('user:id,name')->where('project_id', $project->id)->get()->map(fn ($m) => ['id' => $m->user_id, 'name' => $m->user?->name])->values(),
            'blocked_by' => Dependencies::forIssue($issue, 'blocked'),
            'blocks' => Dependencies::forIssue($issue, 'blocker'),
            'time' => ['minutes' => (int) TimeEntry::where('issue_id', $issue->id)->sum('minutes'), 'mine_running' => Timer::where('user_id', $user->id)->where('issue_id', $issue->id)->exists(), 'can_log' => $this->projects->can($user, $project, 'time_log')],
            'version_options' => Version::where('project_id', $project->id)->where('status', '!=', 'cancelada')->orderBy('id')->get(['id', 'name', 'status']),
            'code' => $seesCode ? [
                'pull_requests' => $links->pluck('pullRequest')->filter()->sortByDesc('number')->map(fn ($p) => ['number' => $p->number, 'title' => $p->title, 'state' => $p->state, 'url' => $p->url])->values(),
                'commits' => $links->pluck('commit')->filter()->map(fn ($c) => ['short' => substr($c->sha, 0, 7), 'message' => $c->message, 'url' => $c->url])->values(),
            ] : null,
        ]]);
    }

    public function update(Request $request, Project $project, int $number, IssueService $service): JsonResponse
    {
        $issue = $this->findIssue($project, $number);
        $data = $request->validate($this->rules(false));
        // Quien aprueba (QA, revisión) puede mover el estado, el orden y marcar criterios sin poder editar el resto.
        $onlyFlow = array_diff(array_keys($data), ['status_id', 'rank', 'acceptance_criteria']) === [];
        if (! ($onlyFlow && $this->projects->can($request->user(), $project, 'approve'))) {
            $this->authorizeIssueEdit($project, $issue);
        }
        // S32-4 (RN-134): si se envía la versión de la fila y cambian las fechas, otra persona no debe haberlas cambiado antes.
        $rowVersion = $data['row_version'] ?? null;
        unset($data['row_version']);
        if ($rowVersion !== null && (array_key_exists('start_on', $data) || array_key_exists('due_on', $data)) && (int) $issue->row_version !== (int) $rowVersion) {
            return response()->json(['message' => "Otra persona cambió las fechas de {$issue->key()} mientras la mirabas. Vuelve a cargarla.", 'conflict' => true, 'data' => ['start_on' => $issue->start_on?->toDateString(), 'due_on' => $issue->due_on?->toDateString(), 'row_version' => (int) $issue->row_version]], 409);
        }
        if ($data === []) {
            return response()->json(['message' => 'Sin cambios.', 'data' => $this->row($project, $issue->fresh(['assignee:id,name', 'labels:id,name,color', 'type:id,key,name,color']))]);
        }
        $service->update($issue, $data, $request->user());

        return response()->json(['message' => 'Guardado.', 'data' => $this->row($project, $issue->fresh(['assignee:id,name', 'labels:id,name,color', 'type:id,key,name,color']))]);
    }

    /**
     * S33 (UX-02): acciones masivas de la Lista y la Tabla (asignar, mover de sprint, cambiar estado, etiquetar).
     * Con `preview` responde cuántas cambian sin guardar; al confirmar, aplica una por una con las mismas reglas de la ficha
     * (permisos, flujo de estados, avisos) e informa las que no se pudieron cambiar y por qué.
     */
    public function bulk(Request $request, Project $project, IssueService $service): JsonResponse
    {
        $data = $request->validate([
            'numbers' => ['required', 'array', 'min:1', 'max:200'],
            'numbers.*' => ['integer'],
            'action' => ['required', Rule::in(['assign', 'sprint', 'status', 'label'])],
            'value' => ['nullable', 'integer'],
            'preview' => ['sometimes', 'boolean'],
        ]);
        $this->authorizeChange($project, $data['action'] === 'status' && ! $this->projects->can($request->user(), $project, 'edit_all') ? 'approve' : 'edit_all');
        $field = ['assign' => 'assignee_id', 'sprint' => 'sprint_id', 'status' => 'status_id', 'label' => 'label_ids'][$data['action']];
        $value = $data['value'] ?? null;
        if (in_array($data['action'], ['status', 'label'], true) && $value === null) {
            return response()->json(['message' => 'Elige el valor que se aplicará.', 'errors' => ['value' => ['Elige el valor que se aplicará.']]], 422);
        }
        $issues = Issue::with('labels:id')->where('project_id', $project->id)->whereIn('number', $data['numbers'])->orderBy('number')->get();
        $changing = $issues->filter(fn (Issue $i) => $data['action'] === 'label' ? ! $i->labels->contains('id', $value) : $i->{$field} !== $value)->values();
        $keys = $changing->map(fn (Issue $i) => "{$project->key}-{$i->number}")->all();
        if ($request->boolean('preview')) {
            return response()->json(['data' => ['selected' => $issues->count(), 'changing' => count($keys), 'keys' => array_slice($keys, 0, 30)]]);
        }

        $done = [];
        $failed = [];
        foreach ($changing as $issue) {
            $issue->setRelation('project', $project);
            try {
                $service->update($issue, $data['action'] === 'label' ? ['label_ids' => [...$issue->labels->pluck('id')->all(), $value]] : [$field => $value], $request->user());
                $done[] = "{$project->key}-{$issue->number}";
            } catch (ValidationException $e) {
                $failed[] = ['key' => "{$project->key}-{$issue->number}", 'reason' => collect($e->errors())->flatten()->first()];
            } catch (\RuntimeException $e) {
                $failed[] = ['key' => "{$project->key}-{$issue->number}", 'reason' => $e->getMessage()];
            }
        }
        if ($done) {
            Activities::log($project, null, 'issue.bulk', 'Cambió '.count($done).' incidencia(s) en lote ('.['assign' => 'responsable', 'sprint' => 'sprint', 'status' => 'estado', 'label' => 'etiqueta'][$data['action']].')');
        }

        return response()->json(['message' => count($done).' incidencia(s) cambiada(s).'.($failed ? ' '.count($failed).' no se pudieron cambiar.' : ''), 'data' => ['done' => $done, 'failed' => $failed]]);
    }

    public function destroy(Project $project, int $number): JsonResponse
    {
        $issue = $this->findIssue($project, $number);
        $this->authorizeIssueEdit($project, $issue);
        $issue->delete();
        Activities::log($project, $issue, 'issue.trash', "Envió a la papelera {$issue->key()}");

        return response()->json(['message' => "{$issue->key()} se envió a la papelera."]);
    }

    public function clone(Request $request, Project $project, int $number, IssueService $service): JsonResponse
    {
        $this->authorizeProject($project, 'create');
        $issue = $this->findIssue($project, $number)->load('labels');
        $copy = $service->create($project, [
            'type_id' => $issue->type_id,
            'title' => mb_substr('Copia de '.$issue->title, 0, 200),
            'description' => $issue->description,
            'acceptance_criteria' => array_map(fn ($c) => ['text' => $c['text'], 'done' => false], $issue->acceptance_criteria ?? []),
            'priority' => $issue->priority,
            'points' => $issue->points,
            'component_id' => $issue->component_id,
            'custom_values' => $issue->custom_values ?? [],
            'label_ids' => $issue->labels->pluck('id')->all(),
        ], $request->user());

        return response()->json(['data' => ['number' => $copy->number], 'message' => "Se creó {$copy->key()}."], 201);
    }

    public function comment(Request $request, Project $project, int $number): JsonResponse
    {
        $this->authorizeProject($project, 'comment');
        $issue = $this->findIssue($project, $number);
        $data = $request->validate(['body' => ['required', 'string', 'max:10000']]);
        IssueComment::create(['issue_id' => $issue->id, 'user_id' => $request->user()->id, 'body' => trim($data['body'])]);
        Activities::log($project, $issue, 'issue.comment', "Comentó en {$issue->key()}");
        app(IssueEvents::class)->commented($issue, $request->user(), $data['body']);

        return response()->json(['message' => 'Comentario publicado.'], 201);
    }

    /** «Seguir» una incidencia: avisos de sus cambios y comentarios (S7b-2). */
    public function follow(Request $request, Project $project, int $number): JsonResponse
    {
        $this->authorizeProject($project);
        IssueEvents::follow($this->findIssue($project, $number), $request->user()->id);

        return response()->json(['message' => 'Ahora sigues esta incidencia.']);
    }

    public function unfollow(Request $request, Project $project, int $number): JsonResponse
    {
        $this->authorizeProject($project);
        IssueFollower::where('issue_id', $this->findIssue($project, $number)->id)->where('user_id', $request->user()->id)->delete();

        return response()->json(['message' => 'Ya no sigues esta incidencia.']);
    }

    /** Solo quien escribió el comentario puede editarlo o borrarlo. */
    public function updateComment(Request $request, Project $project, int $number, int $comment): JsonResponse
    {
        $this->authorizeProject($project, 'comment');
        $model = $this->ownComment($project, $number, $comment);
        $data = $request->validate(['body' => ['required', 'string', 'max:10000']]);
        $model->update(['body' => trim($data['body'])]);

        return response()->json(['message' => 'Comentario editado.']);
    }

    public function destroyComment(Project $project, int $number, int $comment): JsonResponse
    {
        $this->authorizeProject($project, 'comment');
        $this->ownComment($project, $number, $comment)->delete();

        return response()->json(['message' => 'Comentario borrado.']);
    }

    public function activity(Request $request, Project $project): JsonResponse
    {
        $this->authorizeProject($project);
        $page = Activity::with('user:id,name')->where('project_id', $project->id)->orderByDesc('id')->paginate(40);

        return response()->json([
            'data' => $page->getCollection()->map(fn (Activity $a) => ['id' => $a->id, 'at' => $a->created_at?->toIso8601String(), 'user' => $a->user?->name ?? 'Sistema', 'summary' => $a->summary])->values(),
            'meta' => ['page' => $page->currentPage(), 'pages' => $page->lastPage()],
        ]);
    }

    private function ownComment(Project $project, int $number, int $comment): IssueComment
    {
        $issue = $this->findIssue($project, $number);
        $model = IssueComment::where('issue_id', $issue->id)->findOrFail($comment);
        if ($model->user_id !== request()->user()->id) {
            abort(response()->json(['message' => 'Solo puedes cambiar tus propios comentarios.'], 403));
        }

        return $model;
    }

    /** @return array<string, mixed> */
    private function row(Project $project, Issue $i): array
    {
        return [
            'id' => $i->id,
            'number' => $i->number,
            'key' => $project->key.'-'.$i->number,
            'title' => $i->title,
            'type' => $i->type?->only(['id', 'key', 'name', 'color']),
            'status_id' => $i->status_id,
            'priority' => $i->priority,
            'assignee' => $i->assignee?->only(['id', 'name']),
            'sprint_id' => $i->sprint_id,
            'points' => $i->points,
            'due_on' => $i->due_on?->toDateString(),
            'start_on' => $i->start_on?->toDateString(),
            'row_version' => (int) $i->row_version,
            'estimate_hours' => $i->estimate_hours,
            'rank' => $i->rank,
            'labels' => $i->labels->map->only(['id', 'name', 'color'])->values(),
            'parent_number' => $i->parent?->number,
            'subtasks_count' => $i->subtasks_count ?? null,
            'criteria_total' => count($i->acceptance_criteria ?? []),
            'criteria_done' => collect($i->acceptance_criteria ?? [])->where('done', true)->count(),
            'version_id' => $i->version_id,
            // S46 (KIT-01, KIT-02): código de la historia del kit, si está retirada y si hay que volver a verificarla.
            'kit_code' => $i->kit_code,
            'kit_status' => $i->kit_status,
            'kit_needs_review' => (bool) $i->kit_needs_review,
        ];
    }

    /** @return array<string, mixed> */
    private function rules(bool $creating): array
    {
        $req = $creating ? 'required' : 'sometimes';

        return [
            'type_id' => [$req, 'integer'],
            'title' => [$req, 'string', 'min:2', 'max:200'],
            'description' => ['nullable', 'string', 'max:20000'],
            'acceptance_criteria' => ['nullable', 'array', 'max:30'],
            'acceptance_criteria.*.text' => ['required', 'string', 'max:300'],
            'acceptance_criteria.*.done' => ['boolean'],
            'acceptance_criteria.*.cid' => ['nullable', 'integer'], // S29: número del criterio
            'status_id' => ['sometimes', 'integer'],
            'priority' => [$creating ? 'nullable' : 'sometimes', Rule::in(Issue::PRIORITIES)],
            'assignee_id' => ['nullable', 'integer'],
            'sprint_id' => ['nullable', 'integer'],
            'parent_id' => ['nullable', 'integer'],
            'component_id' => ['nullable', 'integer'],
            'points' => ['nullable', 'integer', 'min:0', 'max:100'],
            'due_on' => ['nullable', 'date_format:Y-m-d'],
            'start_on' => ['nullable', 'date_format:Y-m-d'],
            'row_version' => ['nullable', 'integer'],
            'estimate_hours' => ['nullable', 'numeric', 'min:0', 'max:999'],
            'custom_values' => ['nullable', 'array'],
            'label_ids' => ['nullable', 'array', 'max:20'],
            'label_ids.*' => ['integer'],
            'rank' => ['sometimes', 'numeric'],
            'version_id' => ['nullable', 'integer'],
            'requirement_ids' => ['nullable', 'array', 'max:20'],
            'requirement_ids.*' => ['integer'],
        ];
    }
}

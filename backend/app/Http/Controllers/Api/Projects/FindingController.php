<?php

namespace App\Http\Controllers\Api\Projects;

use App\Models\Finding;
use App\Models\FindingEvent;
use App\Models\FindingOccurrence;
use App\Models\Project;
use App\Models\SecAsset;
use App\Models\User;
use App\Support\Audit\AuditLogger;
use App\Support\Delivery\Findings;
use App\Support\Delivery\Standard;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use RuntimeException;

/**
 * Proyecto · Seguridad · Hallazgos (S5): lista con filtros, ficha, asignar, cambiar estado, crear
 * incidencia, acciones en lote y decisiones (falso positivo o riesgo aceptado).
 * Ver: «Ver seguridad». Atender: «Atender hallazgos». Decidir: «Aceptar riesgos».
 */
class FindingController extends ProjectBaseController
{
    private const PER_PAGE = 50;

    private const MAX_PER_PAGE = 200;

    public function index(Request $request, Project $project): JsonResponse
    {
        $this->authorizeProject($project, 'sec_view');
        $f = $request->validate([
            'status' => ['nullable', Rule::in(['abiertos', 'todos', 'decididos', ...array_keys(Finding::STATUSES)])],
            'priority' => ['nullable', Rule::in(Finding::LEVELS)],
            'category' => ['nullable', Rule::in(['sast', 'secreto', 'sca', 'dast', 'licencia', 'pentest', 'sospecha', 'datos', 'movil', 'nube', 'llm'])],
            'asset_id' => ['nullable', 'integer'],
            'sla' => ['nullable', Rule::in(['vencidos', '7dias'])],
            'point' => ['nullable', 'string', 'max:4'],
            'q' => ['nullable', 'string', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:5', 'max:200'],
            'all' => ['nullable', 'boolean'],
        ]);

        $query = Finding::with(['asset:id,name', 'assignee:id,name', 'issue:id,project_id,number'])->where('project_id', $project->id);
        $status = $f['status'] ?? 'abiertos';
        match ($status) {
            'abiertos' => $query->whereIn('status', Finding::OPEN),
            'decididos' => $query->whereIn('status', ['falso_positivo', 'riesgo_aceptado']),
            'todos' => null,
            default => $query->where('status', $status),
        };
        foreach (['priority', 'category', 'asset_id'] as $field) {
            if (! empty($f[$field])) {
                $query->where($field, $f[$field]);
            }
        }
        if (($f['sla'] ?? null) === 'vencidos') {
            $query->whereIn('status', Finding::OPEN)->whereDate('due_on', '<', today());
        } elseif (($f['sla'] ?? null) === '7dias') {
            $query->whereIn('status', Finding::OPEN)->whereBetween('due_on', [today()->toDateString(), today()->addDays(7)->toDateString()]);
        }
        if (! empty($f['point'])) {
            $this->filterByPoint($query, strtoupper($f['point']));
        }
        if (! empty($f['q'])) {
            $q = '%'.str_replace(['%', '_'], ['\%', '\_'], $f['q']).'%';
            $query->where(fn (Builder $w) => $w->where('title', 'ilike', $q)->orWhere('file', 'ilike', $q)->orWhere('cve', 'ilike', $q)->orWhere('package', 'ilike', $q)->orWhere('location', 'ilike', $q));
        }

        $total = (clone $query)->count();
        // S26 (TEC-11): nunca más de 200 por página; la lista completa sale por la exportación (Informes).
        $perPage = ! empty($f['per_page']) ? min((int) $f['per_page'], self::MAX_PER_PAGE) : (! empty($f['all']) ? self::MAX_PER_PAGE : self::PER_PAGE);
        $rows = $query->orderByRaw("case priority when 'critica' then 0 when 'alta' then 1 when 'media' then 2 else 3 end")->orderBy('due_on')->orderByDesc('id')
            ->forPage($f['page'] ?? 1, $perPage)->get();
        $points = $this->pointsByFinding($project, $rows->pluck('id')->all());
        $counts = Finding::where('project_id', $project->id)->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status');

        return response()->json(['data' => [
            'rows' => $rows->map(fn (Finding $x) => $this->row($x, $project) + ['points' => $points[$x->id] ?? []])->values(),
            'total' => $total,
            'per_page' => $perPage,
            'counts' => ['abiertos' => (int) collect(Finding::OPEN)->sum(fn ($s) => $counts[$s] ?? 0)] + collect(Finding::STATUSES)->map(fn ($n, $s) => (int) ($counts[$s] ?? 0))->all(),
            'assets' => SecAsset::where('project_id', $project->id)->orderBy('name')->get(['id', 'name']),
            'people' => $this->assignable($project),
            'can' => $this->can($request, $project),
        ]]);
    }

    public function show(Request $request, Project $project, int $finding): JsonResponse
    {
        $this->authorizeProject($project, 'sec_view');
        $model = $this->find($project, $finding);
        $model->load(['asset:id,name,criticality,kind', 'assignee:id,name', 'decider:id,name', 'issue.status:id,name,category']);
        $explain = config('cwe_es.cwe.'.$model->cwe) ?? config('cwe_es.category.'.$model->category);
        $events = FindingEvent::with('user:id,name')->where('finding_id', $model->id)->orderByDesc('id')->limit(100)->get();
        $occurrences = FindingOccurrence::where('finding_id', $model->id)->orderByDesc('id')->limit(20)->get();
        $seen = FindingOccurrence::where('finding_id', $model->id)->distinct('job_id')->count('job_id');

        return response()->json(['data' => $this->row($model, $project) + [
            'severity' => $model->severity,
            'priority_reason' => $model->priority_reason,
            'engine' => $model->engine,
            'rule_id' => $model->rule_id,
            'cwe' => $model->cwe,
            'cve' => $model->cve,
            'cvss' => $model->cvss,
            'package' => $model->package,
            'package_version' => $model->package_version,
            'fixed_version' => $model->fixed_version,
            'file' => $model->file,
            'line' => $model->line,
            'location' => $model->location,
            'snippet' => $model->snippet,
            'snippet_purged_at' => $model->snippet_purged_at?->toIso8601String(),
            'description' => $model->description,
            'asset' => $model->asset?->only(['id', 'name', 'criticality', 'kind']),
            'first_seen_at' => $model->first_seen_at?->toIso8601String(),
            'last_seen_at' => $model->last_seen_at?->toIso8601String(),
            'seen_count' => $seen,
            'reopened_count' => $model->reopened_count,
            'explanation' => $explain ? ['name' => $explain[0], 'what' => $explain[1], 'fix' => $explain[2]] : null,
            'decision' => $model->decided_at ? ['reason' => $model->decision_reason, 'expires_on' => $model->decision_expires_on?->toDateString(), 'by' => $model->decider?->name, 'at' => $model->decided_at->toIso8601String()] : null,
            'issue_detail' => $model->issue ? ['key' => $model->issue->key(), 'title' => $model->issue->title, 'status' => $model->issue->status?->name] : null,
            'events' => $events->map(fn (FindingEvent $e) => ['at' => $e->created_at->toIso8601String(), 'text' => $e->text, 'by' => $e->user?->name])->values(),
            'occurrences' => $occurrences->map(fn (FindingOccurrence $o) => ['job_id' => $o->job_id, 'engine' => $o->engine, 'at' => $o->created_at?->toIso8601String()])->values(),
            'people' => $this->assignable($project),
            'can' => $this->can($request, $project),
        ]]);
    }

    public function update(Request $request, Project $project, int $finding, Findings $findings): JsonResponse
    {
        $this->authorizeChange($project, 'sec_triage');
        $model = $this->find($project, $finding);
        $data = $request->validate([
            'assignee_id' => ['sometimes', 'nullable', 'integer'],
            'status' => ['sometimes', Rule::in(['nuevo', 'en_correccion', 'corregido'])],
        ]);

        try {
            if (array_key_exists('assignee_id', $data)) {
                $findings->assign($model, $data['assignee_id'] ? User::find($data['assignee_id']) ?? throw new RuntimeException('Esa persona no ve la seguridad de este proyecto.') : null, $request->user());
            }
            if (isset($data['status'])) {
                $findings->setStatus($model, $data['status'], $request->user());
            }
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['message' => isset($data['status']) && $data['status'] === 'corregido' ? 'Marcado como corregido. El próximo escaneo lo confirma y lo cierra.' : 'Hallazgo guardado.']);
    }

    public function createIssue(Request $request, Project $project, int $finding, Findings $findings): JsonResponse
    {
        $this->authorizeChange($project, 'sec_triage');
        $this->authorizeProject($project, 'create');
        try {
            $issue = $findings->createIssue($this->find($project, $finding), $request->user());
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['data' => ['key' => $issue->key(), 'number' => $issue->number], 'message' => "Incidencia {$issue->key()} creada."], 201);
    }

    /** Acciones en lote: asignar, cambiar estado o crear una incidencia por cada hallazgo. */
    public function bulk(Request $request, Project $project, Findings $findings): JsonResponse
    {
        $this->authorizeChange($project, 'sec_triage');
        $data = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:100'],
            'ids.*' => ['integer'],
            'action' => ['required', Rule::in(['assign', 'status', 'issue'])],
            'assignee_id' => ['nullable', 'integer'],
            'status' => ['required_if:action,status', 'nullable', Rule::in(['nuevo', 'en_correccion', 'corregido'])],
        ]);
        if ($data['action'] === 'issue') {
            $this->authorizeProject($project, 'create');
        }
        $models = Finding::where('project_id', $project->id)->whereIn('id', $data['ids'])->get();
        if ($models->count() !== count(array_unique($data['ids']))) {
            return response()->json(['message' => 'Algunos hallazgos no son de este proyecto.'], 404);
        }
        $assignee = ! empty($data['assignee_id']) ? User::find($data['assignee_id']) : null;
        $done = 0;
        $skipped = [];
        foreach ($models as $model) {
            try {
                match ($data['action']) {
                    'assign' => $findings->assign($model, $assignee, $request->user()),
                    'status' => $findings->setStatus($model, $data['status'], $request->user()),
                    'issue' => $findings->createIssue($model, $request->user()),
                };
                $done++;
            } catch (RuntimeException $e) {
                $skipped[] = "#{$model->id}: {$e->getMessage()}";
            }
        }

        return response()->json(['data' => ['done' => $done, 'skipped' => $skipped], 'message' => "Listo: {$done} de {$models->count()}.".($skipped ? ' Sin cambio: '.implode(' ', array_slice($skipped, 0, 3)) : '')]);
    }

    public function decide(Request $request, Project $project, int $finding, Findings $findings, AuditLogger $audit): JsonResponse
    {
        $this->authorizeChange($project, 'sec_accept');
        $model = $this->find($project, $finding);
        $data = $request->validate([
            'decision' => ['required', Rule::in(['falso_positivo', 'riesgo_aceptado'])],
            'reason' => ['required', 'string', 'min:10', 'max:2000'],
            'expires_on' => ['required_if:decision,riesgo_aceptado', 'nullable', 'date_format:Y-m-d', 'after:today', 'before_or_equal:'.today()->addDays(365)->toDateString()],
        ], [
            'reason.required' => 'La justificación es obligatoria.',
            'reason.min' => 'Explica el motivo (al menos 10 caracteres).',
            'expires_on.required_if' => 'Indica hasta cuándo se acepta el riesgo.',
            'expires_on.before_or_equal' => 'El riesgo se acepta por 365 días como máximo.',
            'expires_on.after' => 'La fecha debe ser futura.',
        ]);
        $findings->decide($model, $data['decision'], trim($data['reason']), $data['expires_on'] ?? null, $request->user());
        $audit->record('security.finding_decision', ($data['decision'] === 'falso_positivo' ? 'Marcó como falso positivo' : 'Aceptó el riesgo de')." el hallazgo #{$model->id} en {$project->key}", $model, null, ['decision' => $data['decision'], 'motivo' => $data['reason'], 'vence' => $data['expires_on'] ?? null]);

        return response()->json(['message' => 'Decisión guardada.']);
    }

    public function revokeDecision(Request $request, Project $project, int $finding, Findings $findings, AuditLogger $audit): JsonResponse
    {
        $this->authorizeChange($project, 'sec_accept');
        $model = $this->find($project, $finding);
        if (! in_array($model->status, ['falso_positivo', 'riesgo_aceptado'], true)) {
            return response()->json(['message' => 'Este hallazgo no tiene una decisión.'], 422);
        }
        $findings->revokeDecision($model, $request->user());
        $audit->record('security.finding_decision', "Quitó la decisión del hallazgo #{$model->id} en {$project->key}", $model);

        return response()->json(['message' => 'El hallazgo vuelve a estar abierto.']);
    }

    private function find(Project $project, int $id): Finding
    {
        $finding = Finding::where('project_id', $project->id)->find($id);
        if (! $finding) {
            abort(response()->json(['message' => 'No encontramos ese hallazgo.'], 404));
        }
        $finding->setRelation('project', $project);

        return $finding;
    }

    /** @return array<string, mixed> */
    private function row(Finding $f, Project $project): array
    {
        return [
            'id' => $f->id,
            'title' => $f->title,
            'where' => $f->file ? $f->file.($f->line ? ":{$f->line}" : '') : ($f->location ?? ($f->package ? $f->package.($f->package_version ? " {$f->package_version}" : '') : null)),
            'category' => $f->category,
            'priority' => $f->priority,
            'status' => $f->status,
            'asset' => $f->asset?->name,
            'asset_id' => $f->asset_id,
            'assignee' => $f->assignee ? ['id' => $f->assignee->id, 'name' => $f->assignee->name] : null,
            'due_on' => $f->due_on?->toDateString(),
            'overdue' => $f->isOpen() && $f->due_on?->lt(today()),
            'issue' => $f->issue ? $project->key.'-'.$f->issue->number : null,
            'cwe' => $f->cwe,
            'cve' => $f->cve,
        ];
    }

    /** Puntos del Estándar que bloquea cada hallazgo abierto (S4 por CWE-89, S12 por dependencias…). */
    private function pointsByFinding(Project $project, array $ids): array
    {
        if ($ids === [] || ! $project->apply_delivery_standard) {
            return [];
        }
        $out = [];
        foreach (app(Standard::class)->evaluate($project)['items'] as $item) {
            foreach ($item['findings'] as $id) {
                if (in_array($id, $ids, true)) {
                    $out[$id][] = $item['code'];
                }
            }
        }

        return $out;
    }

    private function filterByPoint(Builder $query, string $code): void
    {
        $item = Standard::item($code);
        $cwes = [];
        $categories = [];
        $alerts = [];
        foreach ($item['auto_rule'] ?? [] as $rule) {
            $cwes = [...$cwes, ...($rule['filter']['cwe'] ?? [])];
            $categories = [...$categories, ...array_map(fn ($c) => $c === 'secret' ? 'secreto' : $c, $rule['filter']['category'] ?? [])];
            $alerts = [...$alerts, ...($rule['alerts'] ?? [])];
        }
        $query->where(function (Builder $w) use ($cwes, $categories, $alerts): void {
            $w->whereRaw('1 = 0');
            if ($cwes) {
                $w->orWhereIn('cwe', $cwes);
            }
            if ($categories) {
                $w->orWhereIn('category', $categories);
            }
            if ($alerts) {
                $w->orWhere(fn (Builder $z) => $z->where('engine', 'zap')->whereIn('rule_id', $alerts));
            }
        });
    }

    /** @return list<array{id: int, name: string}> */
    private function assignable(Project $project): array
    {
        $user = request()->user();

        return User::withoutPlatformAdmins()->whereIn('id', DB::table('project_members')->where('project_id', $project->id)->select('user_id'))->orderBy('name')->get(['id', 'name'])
            ->filter(fn (User $u) => $this->projects->can($u, $project, 'sec_view'))
            ->map(fn (User $u) => ['id' => $u->id, 'name' => $u->name])->values()->all() ?: ($user ? [['id' => $user->id, 'name' => $user->name]] : []);
    }

    /** @return array<string, bool> */
    private function can(Request $request, Project $project): array
    {
        $open = ! $project->isArchived();
        $u = $request->user();

        return [
            'triage' => $open && $this->projects->can($u, $project, 'sec_triage'),
            'accept' => $open && $this->projects->can($u, $project, 'sec_accept'),
            'create_issue' => $open && $this->projects->can($u, $project, 'sec_triage') && $this->projects->can($u, $project, 'create'),
            'export' => $this->projects->can($u, $project, 'export'),
        ];
    }
}

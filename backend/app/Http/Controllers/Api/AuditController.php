<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Audit;
use App\Models\AuditComment;
use App\Models\AuditControl;
use App\Models\AuditFinding;
use App\Models\AuditReport;
use App\Models\AuditResult;
use App\Models\AuditStandard;
use App\Models\AuditStandardScope;
use App\Models\Finding;
use App\Models\Membership;
use App\Models\Project;
use App\Models\ProjectMember;
use App\Models\ProjectReport;
use App\Models\SecAsset;
use App\Models\User;
use App\Models\Version;
use App\Support\Audit\AuditLogger;
use App\Support\Audits\Audits;
use App\Support\Audits\Catalog;
use App\Support\Audits\ReportBuilder;
use App\Support\Audits\Suggestions;
use App\Support\Auth\MfaService;
use App\Support\Files\FileStore;
use App\Support\Notify\Notifier;
use App\Support\Projects\Activities;
use App\Support\Projects\ProjectAccess;
use App\Support\Tenancy\OrgContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Auditorías (S11): lista, alta con alcance y normas, evaluación de controles, hallazgos que entran
 * al informe (con pentest manual), flujo Planificada → En ejecución → En revisión → Emitida →
 * Revocada, informe PDF con QR, portal del cliente auditado y la página pública de verificación.
 *
 * Quién puede qué (S11-2, S11-6):
 *  - ver la auditoría: quien tiene «Auditar» o «Emitir informes» en el proyecto;
 *  - evaluar y cargar pentest: quien tiene «Auditar» y no es el revisor de esa auditoría;
 *  - devolver, emitir, corregir y revocar: solo el revisor asignado (con «Emitir informes»), que no
 *    puede ser el auditor; emitir y revocar piden el código del segundo factor (firma simple);
 *  - el cliente auditado («Portal del cliente») ve solo las auditorías marcadas «Visible para el cliente».
 */
class AuditController extends Controller
{
    /** Nombres cortos de las normas de fábrica para las listas. */
    private const SHORT = ['OWASP10' => 'Top 10', 'OWASPAPI10' => 'API Top 10', 'OWASPLLM10' => 'LLM Top 10', 'MASVS' => 'MASVS', 'ISO25010' => 'ISO 25010', 'ISO27001' => 'ISO 27001', 'LPDP29733' => 'Ley 29733', 'SBS504' => 'SBS 504'];

    public function __construct(private readonly ProjectAccess $projects, private readonly Audits $audits) {}

    // ───────────────────────── Lista y catálogo ─────────────────────────

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $projects = $this->projects->visibleQuery($user)->get(['id', 'name', 'key', 'status', 'visibility', 'org_id']);
        $team = $projects->filter(fn (Project $p) => $this->projects->can($user, $p, 'audit_perform') || $this->projects->can($user, $p, 'audit_issue'));
        $creatable = $projects->filter(fn (Project $p) => ! $p->isArchived() && $this->projects->can($user, $p, 'audit_perform'));

        $rows = Audit::with(['project:id,name,key', 'auditor:id,name', 'reviewer:id,name', 'scopes.standard:id,code,name,version'])
            ->whereIn('project_id', $team->pluck('id')->all() ?: [0])->orderByDesc('code')->get()
            ->map(fn (Audit $a) => $this->summaryRow($a));

        return response()->json(['data' => [
            'audits' => $rows,
            'projects' => $creatable->map(fn (Project $p) => ['id' => $p->id, 'name' => $p->name, 'key' => $p->key])->values(),
            'next_code' => Audits::nextCode(),
            'statuses' => Audit::STATUSES,
            'verdicts' => Audit::VERDICTS,
        ]]);
    }

    /** Para el menú: si la persona audita o revisa en algún proyecto, y si ve alguna auditoría como cliente. */
    public function access(Request $request): JsonResponse
    {
        $user = $request->user();
        $projects = $this->projects->visibleQuery($user)->get();
        $team = $projects->contains(fn (Project $p) => $this->projects->can($user, $p, 'audit_perform') || $this->projects->can($user, $p, 'audit_issue'));
        $clientProjects = $projects->filter(fn (Project $p) => $this->projects->can($user, $p, 'audit_portal'))->pluck('id')->all();
        $portal = $clientProjects !== [] && Audit::whereIn('project_id', $clientProjects)->where('visible_to_client', true)->exists();

        return response()->json(['data' => ['team' => $team, 'portal' => $portal]]);
    }

    public function standards(): JsonResponse
    {
        $rows = AuditStandard::withCount('controls')->orderByRaw('org_id is not null')->orderBy('id')->get()->map(fn (AuditStandard $s) => [
            'id' => $s->id, 'code' => $s->code, 'name' => $s->name, 'version' => $s->version, 'dimension' => $s->dimension, 'has_levels' => $s->has_levels,
            'controls' => $s->controls_count, 'factory' => $s->isFactory(), 'attribution' => $s->attribution, 'source_url' => $s->source_url,
            'levels' => $s->has_levels ? [1 => AuditControl::where('standard_id', $s->id)->where('level', '<=', 1)->count(), 2 => AuditControl::where('standard_id', $s->id)->where('level', '<=', 2)->count(), 3 => $s->controls_count] : null,
        ]);

        return response()->json(['data' => ['standards' => $rows, 'dimensions' => AuditStandard::DIMENSIONS]]);
    }

    /** Norma propia desde un CSV «código;título;capítulo» (S11-1). Solo quien administra la organización. */
    public function storeStandard(Request $request, AuditLogger $log): JsonResponse
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'max:20', 'regex:/^[A-Za-z0-9._-]+$/'],
            'name' => ['required', 'string', 'max:255'],
            'version' => ['nullable', 'string', 'max:30'],
            'dimension' => ['required', Rule::in(array_keys(AuditStandard::DIMENSIONS))],
            'file' => ['required', 'file', 'max:2048', 'mimes:csv,txt'],
        ], ['code.regex' => 'El código solo lleva letras, números, punto, guion y guion bajo.']);
        if (AuditStandard::where('code', strtoupper($data['code']))->exists()) {
            return response()->json(['message' => 'Ya hay una norma con ese código.', 'errors' => ['code' => ['Ya existe.']]], 422);
        }
        $controls = Catalog::parseCsv((string) file_get_contents($request->file('file')->getRealPath()));
        if ($controls === [] || count($controls) > 2000) {
            return response()->json(['message' => 'El CSV debe tener entre 1 y 2000 controles con «código;título».', 'errors' => ['file' => ['Revisa el archivo.']]], 422);
        }
        $standard = DB::transaction(function () use ($data, $controls) {
            $s = AuditStandard::create(['code' => strtoupper($data['code']), 'name' => $data['name'], 'version' => $data['version'] ?? null, 'dimension' => $data['dimension'], 'has_levels' => false]);
            foreach (collect($controls)->unique('code')->values() as $i => $c) {
                AuditControl::create(['standard_id' => $s->id, 'code' => $c['code'], 'title' => $c['title'], 'chapter' => $c['chapter'], 'sort' => $i]);
            }

            return $s;
        });
        $log->record('audit.standard_create', "Creó la norma propia {$standard->code} con ".count($controls).' controles', $standard);

        return response()->json(['message' => "Norma {$standard->code} creada.", 'data' => ['id' => $standard->id]], 201);
    }

    public function destroyStandard(AuditStandard $standard, AuditLogger $log): JsonResponse
    {
        if ($standard->isFactory()) {
            return response()->json(['message' => 'Las normas de fábrica no se quitan.'], 403);
        }
        if (AuditStandardScope::where('standard_id', $standard->id)->exists()) {
            return response()->json(['message' => 'Esa norma ya se usa en una auditoría y no se quita.'], 422);
        }
        $standard->delete();
        $log->record('audit.standard_delete', "Quitó la norma propia {$standard->code}", null);

        return response()->json(['message' => 'Norma quitada.']);
    }

    public function library(): JsonResponse
    {
        $own = json_decode((string) file_get_contents(resource_path('audits/pentest_library.json')), true)['items'];
        $standard = collect(json_decode((string) file_get_contents(resource_path('audits/finding_library.json')), true)['items'])
            ->map(fn ($i) => ['code' => $i['code'], 'title' => $i['title'], 'severity' => $i['severity'], 'cwe' => null, 'description' => null]);

        return response()->json(['data' => [...$own, ...$standard->all()]]);
    }

    /** Personas del proyecto que pueden ser auditor o revisor, y los activos y versiones para el alcance. */
    public function projectOptions(Request $request, Project $project): JsonResponse
    {
        $this->mustSee($request->user(), $project, 'audit_perform');

        return response()->json(['data' => $this->options($project)]);
    }

    // ───────────────────────── Alta, detalle y cambios ─────────────────────────

    public function store(Request $request, AuditLogger $log): JsonResponse
    {
        $data = $request->validate($this->rules(true), $this->messages());
        $project = Project::find($data['project_id']);
        if (! $project) {
            return response()->json(['message' => 'No encontramos ese proyecto.'], 404);
        }
        $this->mustSee($request->user(), $project, 'audit_perform');
        if ($project->isArchived()) {
            return response()->json(['message' => 'El proyecto está archivado: es de solo lectura.'], 403);
        }
        $this->checkPeople($project, (int) $data['auditor_id'], (int) $data['reviewer_id']);

        $audit = DB::transaction(function () use ($data, $project, $request) {
            $audit = Audit::create([
                'project_id' => $project->id, 'code' => Audits::nextCode(), 'title' => $data['title'], 'client_name' => $data['client_name'], 'provider_name' => $data['provider_name'] ?? null,
                'auditor_id' => $data['auditor_id'], 'reviewer_id' => $data['reviewer_id'], 'status' => 'planificada', 'created_by' => $request->user()->id,
            ]);
            $this->applyScope($audit, $data, $project);

            return $audit;
        });
        $log->record('audit.create', "Creó la auditoría {$audit->code} «{$audit->title}» ({$project->key})", $audit);
        Activities::log($project, null, 'audit.create', "Creó la auditoría {$audit->code}");

        return response()->json(['message' => "Auditoría {$audit->code} creada.", 'data' => ['id' => $audit->id, 'code' => $audit->code]], 201);
    }

    public function show(Request $request, Audit $audit): JsonResponse
    {
        $user = $request->user();
        $project = $this->projectOf($audit);
        $this->mustBeTeam($user, $audit, $project);
        $audit->load(['auditor:id,name', 'reviewer:id,name', 'version:id,name', 'scopes.standard']);
        $score = $this->audits->score($audit);

        return response()->json(['data' => [
            'audit' => $this->summaryRow($audit, $score) + [
                'auditor_id' => $audit->auditor_id, 'reviewer_id' => $audit->reviewer_id, 'asset_ids' => array_map('intval', $audit->asset_ids ?: []), 'version_id' => $audit->version_id,
                'scope' => $audit->scope, 'out_of_scope' => $audit->out_of_scope, 'summary' => $audit->summary, 'review_note' => $audit->review_note,
                'visible_to_client' => $audit->visible_to_client, 'started_at' => $audit->started_at, 'submitted_at' => $audit->submitted_at,
                'standards' => $audit->scopes->map(fn ($s) => ['id' => $s->standard_id, 'code' => $s->standard->code, 'name' => $s->standard->name, 'version' => $s->standard->version, 'level' => $s->level, 'has_levels' => $s->standard->has_levels])->values(),
            ],
            'project' => ['id' => $project->id, 'name' => $project->name, 'key' => $project->key],
            'score' => $score,
            'thresholds' => $this->audits->thresholds(),
            'reports' => AuditReport::where('audit_id', $audit->id)->orderByDesc('version')->get()->map(fn (AuditReport $r) => $this->reportRow($r))->values(),
            'comments' => $this->comments($audit),
            'options' => $this->options($project),
            'can' => [
                'perform' => $this->canPerform($user, $audit, $project),
                'issue' => $this->canIssue($user, $audit, $project),
                'edit' => $audit->isEditable() && $this->canPerform($user, $audit, $project),
            ],
        ]]);
    }

    public function update(Request $request, Audit $audit, AuditLogger $log): JsonResponse
    {
        $user = $request->user();
        $project = $this->projectOf($audit);
        $this->mustBeTeam($user, $audit, $project);
        $data = $request->validate($this->rules(false), $this->messages());

        if (array_key_exists('visible_to_client', $data) && count($data) === 1) {
            if (! $this->canPerform($user, $audit, $project) && ! $this->canIssue($user, $audit, $project)) {
                return $this->forbidden();
            }
            $audit->update(['visible_to_client' => (bool) $data['visible_to_client']]);
            $log->record('audit.client_visibility', ($audit->visible_to_client ? 'Mostró' : 'Ocultó')." la auditoría {$audit->code} en el portal del cliente", $audit);

            return response()->json(['message' => $audit->visible_to_client ? 'Ahora el cliente la ve en su portal.' : 'El cliente ya no la ve en su portal.']);
        }
        if (! $this->canPerform($user, $audit, $project)) {
            return $this->forbidden();
        }
        if (! $audit->isEditable()) {
            return response()->json(['message' => 'La auditoría ya está en revisión o emitida: no se cambia. Para corregir un informe emitido, el revisor la reabre como versión nueva.'], 422);
        }
        if (isset($data['auditor_id']) || isset($data['reviewer_id'])) {
            $this->checkPeople($project, (int) ($data['auditor_id'] ?? $audit->auditor_id), (int) ($data['reviewer_id'] ?? $audit->reviewer_id));
        }
        DB::transaction(function () use ($audit, $data, $project) {
            $audit->fill(array_intersect_key($data, array_flip(['title', 'client_name', 'provider_name', 'auditor_id', 'reviewer_id', 'scope', 'out_of_scope', 'summary', 'visible_to_client'])))->save();
            $this->applyScope($audit, $data, $project);
        });
        $log->record('audit.update', "Cambió la auditoría {$audit->code}", $audit);

        return response()->json(['message' => 'Cambios guardados.']);
    }

    public function destroy(Request $request, Audit $audit, AuditLogger $log): JsonResponse
    {
        $project = $this->projectOf($audit);
        $this->mustBeTeam($request->user(), $audit, $project);
        if (! $this->canPerform($request->user(), $audit, $project)) {
            return $this->forbidden();
        }
        if ($audit->status !== 'planificada' || AuditReport::where('audit_id', $audit->id)->exists()) {
            return response()->json(['message' => 'Solo se quita una auditoría planificada. Las que empezaron quedan como registro.'], 422);
        }
        $audit->delete();
        $log->record('audit.delete', "Quitó la auditoría planificada {$audit->code}", null);

        return response()->json(['message' => "Auditoría {$audit->code} quitada."]);
    }

    // ───────────────────────── Controles ─────────────────────────

    public function controls(Request $request, Audit $audit): JsonResponse
    {
        $project = $this->projectOf($audit);
        $this->mustBeTeam($request->user(), $audit, $project);
        $f = $request->validate(['standard_id' => ['nullable', 'integer'], 'filter' => ['nullable', Rule::in(['todos', 'no_cumple', 'pendiente', 'sin_evidencia'])], 'q' => ['nullable', 'string', 'max:100']]);
        $results = AuditResult::with('file:id,name')->where('audit_id', $audit->id)->get()->keyBy('control_id');
        $all = $this->audits->controls($audit);
        // S13-6: los hallazgos abiertos del informe sugieren «No cumple» en OWASP Top 10 y API Top 10; el auditor confirma.
        $suggested = Suggestions::for($audit, $all, $this->audits->findings($audit)->filter(fn (Finding $x) => $x->included));
        $rows = $all
            ->when(! empty($f['standard_id']), fn ($c) => $c->where('standard_id', (int) $f['standard_id']))
            ->map(function (AuditControl $c) use ($results, $suggested) {
                $r = $results[$c->id] ?? null;

                return [
                    'id' => $c->id, 'code' => $c->code, 'title' => $c->title, 'chapter' => $c->chapter, 'level' => $c->level, 'standard' => $c->standard->code, 'standard_id' => $c->standard_id,
                    'result' => $r?->result ?? 'pendiente', 'evidence' => $r?->evidence, 'file' => $r?->file ? ['id' => $r->file->id, 'name' => $r->file->name] : null,
                    'missing_evidence' => $r && in_array($r->result, ['parcial', 'no_cumple'], true) && trim((string) $r->evidence) === '' && ! $r->file_id,
                    'suggestion' => $suggested[$c->id] ?? null,
                ];
            })
            ->filter(fn ($row) => match ($f['filter'] ?? 'todos') {
                'no_cumple' => in_array($row['result'], ['no_cumple', 'parcial'], true),
                'pendiente' => $row['result'] === 'pendiente',
                'sin_evidencia' => $row['missing_evidence'],
                default => true,
            })
            ->when(! empty($f['q']), fn ($c) => $c->filter(fn ($row) => str_contains(mb_strtolower($row['code'].' '.$row['title']), mb_strtolower($f['q']))))
            ->values();

        return response()->json(['data' => ['controls' => $rows->take(500)->values(), 'total' => $rows->count(), 'score' => $this->audits->score($audit), 'results' => AuditResult::RESULTS]]);
    }

    public function evaluate(Request $request, Audit $audit, int $control, FileStore $files): JsonResponse
    {
        $user = $request->user();
        $project = $this->projectOf($audit);
        $this->mustBeTeam($user, $audit, $project);
        if (! $this->canPerform($user, $audit, $project)) {
            return $this->forbidden();
        }
        if ($audit->status !== 'en_ejecucion') {
            return response()->json(['message' => $audit->status === 'planificada' ? 'Primero inicia la auditoría.' : 'La auditoría ya no está en ejecución.'], 422);
        }
        $model = $this->audits->controls($audit)->firstWhere('id', $control);
        if (! $model) {
            return response()->json(['message' => 'Ese control no está en el alcance de la auditoría.'], 404);
        }
        $data = $request->validate([
            'result' => ['required', Rule::in(['pendiente', ...array_keys(AuditResult::RESULTS)])],
            'evidence' => ['nullable', 'string', 'max:5000'],
            'file' => ['nullable', 'file', 'max:10240'],
            'keep_file' => ['nullable', 'boolean'],
        ]);
        if ($data['result'] === 'pendiente') {
            AuditResult::where('audit_id', $audit->id)->where('control_id', $control)->delete();

            return response()->json(['message' => 'Control vuelto a pendiente.']);
        }
        $existing = AuditResult::where('audit_id', $audit->id)->where('control_id', $control)->first();
        $fileId = ($data['keep_file'] ?? true) ? $existing?->file_id : null;
        if ($request->hasFile('file')) {
            try {
                $fileId = $files->store($project, $request->file('file'), ['category' => 'evidencias', 'source' => 'auditoria'], $user, ['pdf', 'imagen', 'texto'], 10 * 1024 * 1024)->id;
            } catch (RuntimeException $e) {
                return response()->json(['message' => $e->getMessage(), 'errors' => ['file' => [$e->getMessage()]]], 422);
            }
        }
        $evidence = trim((string) ($data['evidence'] ?? ''));
        if (in_array($data['result'], ['parcial', 'no_cumple'], true) && $evidence === '' && ! $fileId) {
            return response()->json(['message' => 'Falta evidencia: es obligatoria si no cumple o cumple en parte.', 'errors' => ['evidence' => ['Escribe la evidencia o adjunta un archivo.']]], 422);
        }
        AuditResult::updateOrCreate(['audit_id' => $audit->id, 'control_id' => $control], ['result' => $data['result'], 'evidence' => $evidence ?: null, 'file_id' => $fileId, 'evaluated_by' => $user->id, 'evaluated_at' => now()]);

        return response()->json(['message' => "{$model->code}: ".AuditResult::RESULTS[$data['result']].'.', 'data' => ['score' => $this->audits->score($audit)]]);
    }

    /** Marca en bloque los pendientes de una norma (por ejemplo, «No aplica» al capítulo WebRTC). */
    public function evaluateBulk(Request $request, Audit $audit): JsonResponse
    {
        $user = $request->user();
        $project = $this->projectOf($audit);
        $this->mustBeTeam($user, $audit, $project);
        if (! $this->canPerform($user, $audit, $project)) {
            return $this->forbidden();
        }
        if ($audit->status !== 'en_ejecucion') {
            return response()->json(['message' => 'La auditoría no está en ejecución.'], 422);
        }
        $data = $request->validate(['control_ids' => ['required', 'array', 'max:500'], 'control_ids.*' => ['integer'], 'result' => ['required', Rule::in(['cumple', 'no_aplica'])], 'evidence' => ['nullable', 'string', 'max:5000']]);
        $inScope = $this->audits->controls($audit)->pluck('id')->all();
        $ids = array_values(array_intersect(array_map('intval', $data['control_ids']), $inScope));
        foreach ($ids as $id) {
            AuditResult::updateOrCreate(['audit_id' => $audit->id, 'control_id' => $id], ['result' => $data['result'], 'evidence' => $data['evidence'] ?? null, 'evaluated_by' => $user->id, 'evaluated_at' => now()]);
        }

        return response()->json(['message' => count($ids).' controles marcados como '.mb_strtolower(AuditResult::RESULTS[$data['result']]).'.', 'data' => ['score' => $this->audits->score($audit)]]);
    }

    // ───────────────────────── Hallazgos y pentest ─────────────────────────

    public function findings(Request $request, Audit $audit): JsonResponse
    {
        $project = $this->projectOf($audit);
        $this->mustBeTeam($request->user(), $audit, $project);

        return response()->json(['data' => [
            'findings' => $this->audits->findings($audit)->map(fn (Finding $f) => [
                'id' => $f->id, 'title' => $f->title, 'engine' => $f->engine, 'category' => $f->category, 'asset' => $f->asset?->name, 'priority' => $f->priority, 'status' => $f->status,
                'due_on' => $f->due_on?->toDateString(), 'included' => (bool) $f->included, 'pentest' => (bool) $f->pentest, 'retest' => $f->retest, 'evidence_file_id' => $f->evidence_file_id, 'cwe' => $f->cwe,
            ])->values(),
            'statuses' => Finding::STATUSES,
            'retests' => AuditFinding::RETESTS,
        ]]);
    }

    public function updateFinding(Request $request, Audit $audit, int $finding): JsonResponse
    {
        $user = $request->user();
        $project = $this->projectOf($audit);
        $this->mustBeTeam($user, $audit, $project);
        if (! $this->canPerform($user, $audit, $project)) {
            return $this->forbidden();
        }
        if (! $audit->isEditable()) {
            return response()->json(['message' => 'La auditoría ya está en revisión o emitida.'], 422);
        }
        $model = $this->audits->findings($audit)->firstWhere('id', $finding);
        if (! $model) {
            return response()->json(['message' => 'Ese hallazgo no está en el alcance de la auditoría.'], 404);
        }
        $data = $request->validate(['included' => ['nullable', 'boolean'], 'retest' => ['nullable', Rule::in(array_keys(AuditFinding::RETESTS))]]);
        try {
            if (array_key_exists('included', $data) && $data['included'] !== null) {
                $this->audits->setIncluded($audit, $model, (bool) $data['included'], $user);
            }
            if (! empty($data['retest'])) {
                $this->audits->retest($audit, Finding::find($finding), $data['retest'], $user);
            }
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['message' => 'Hallazgo actualizado.']);
    }

    public function storePentest(Request $request, Audit $audit, FileStore $files, Notifier $notifier): JsonResponse
    {
        $user = $request->user();
        $project = $this->projectOf($audit);
        $this->mustBeTeam($user, $audit, $project);
        if (! $this->canPerform($user, $audit, $project)) {
            return $this->forbidden();
        }
        if ($audit->status !== 'en_ejecucion') {
            return response()->json(['message' => $audit->status === 'planificada' ? 'Primero inicia la auditoría.' : 'La auditoría ya no está en ejecución.'], 422);
        }
        $data = $request->validate([
            'asset_id' => ['required', 'integer'],
            'title' => ['required', 'string', 'max:255'],
            'severity' => ['required', Rule::in(Finding::LEVELS)],
            'description' => ['nullable', 'string', 'max:10000'],
            'cwe' => ['nullable', 'string', 'max:20', 'regex:/^CWE-\d{1,5}$/'],
            'location' => ['nullable', 'string', 'max:500'],
            'file' => ['nullable', 'file', 'max:10240'],
        ], ['cwe.regex' => 'Escribe el CWE como CWE-639.', 'title.required' => 'Escribe el título del hallazgo.']);
        try {
            $fileId = $request->hasFile('file') ? $files->store($project, $request->file('file'), ['category' => 'evidencias', 'source' => 'auditoria'], $user, ['pdf', 'imagen', 'texto'], 10 * 1024 * 1024)->id : null;
            $finding = DB::transaction(fn () => $this->audits->addPentest($audit, $data, $fileId, $user));
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
        if ($fileId) {
            DB::table('files')->where('id', $fileId)->update(['finding_id' => $finding->id]);
        }
        if ($finding->priority === 'critica') {
            $notifier->send(array_diff($notifier->projectLeads($project), [$user->id]), 'finding_critical', "Hallazgo crítico de pentest en {$project->name}: {$finding->title}", "/proyectos/{$project->key}/seguridad/hallazgos/{$finding->id}", $project, true, "finding:{$finding->id}:critical");
        }

        return response()->json(['message' => 'Hallazgo de pentest agregado.', 'data' => ['id' => $finding->id]], 201);
    }

    // ───────────────────────── Flujo, informe y comentarios ─────────────────────────

    public function transition(Request $request, Audit $audit, MfaService $mfa, AuditLogger $log, ReportBuilder $builder, Notifier $notifier): JsonResponse
    {
        $user = $request->user();
        $project = $this->projectOf($audit);
        $this->mustBeTeam($user, $audit, $project);
        $data = $request->validate([
            'action' => ['required', Rule::in(['iniciar', 'enviar', 'devolver', 'emitir', 'corregir', 'revocar'])],
            'note' => ['nullable', 'string', 'max:2000'],
            'reason' => ['nullable', 'string', 'max:2000'],
            'code' => ['nullable', 'string', 'max:20'],
        ]);
        $action = $data['action'];
        $reviewerOnly = in_array($action, ['devolver', 'emitir', 'corregir', 'revocar'], true);
        if ($reviewerOnly ? ! $this->canIssue($user, $audit, $project) : ! $this->canPerform($user, $audit, $project)) {
            return response()->json(['message' => $reviewerOnly ? 'Solo el revisor asignado devuelve, emite, corrige o revoca, y no puede ser el auditor de esta auditoría.' : 'Solo el equipo auditor (no el revisor) inicia y envía a revisión.'], 403);
        }
        if ($project->isArchived()) {
            return response()->json(['message' => 'El proyecto está archivado: es de solo lectura.'], 403);
        }
        $from = ['iniciar' => ['planificada'], 'enviar' => ['en_ejecucion'], 'devolver' => ['en_revision'], 'emitir' => ['en_revision'], 'corregir' => ['emitida'], 'revocar' => ['emitida']][$action];
        if (! in_array($audit->status, $from, true)) {
            return response()->json(['message' => 'Eso no se puede hacer con la auditoría '.mb_strtolower(Audit::STATUSES[$audit->status]).'.'], 422);
        }
        if (in_array($action, ['emitir', 'revocar'], true)) {
            if ($fail = $this->checkMfa($user, $data['code'] ?? null, $mfa, $log, $audit)) {
                return $fail;
            }
        }

        $team = array_values(array_unique([$audit->auditor_id, $audit->reviewer_id]));
        $link = "/auditorias/{$audit->id}";
        switch ($action) {
            case 'iniciar':
                if ($audit->scopes()->count() === 0) {
                    return response()->json(['message' => 'Elige al menos una norma antes de iniciar.'], 422);
                }
                if (empty($audit->asset_ids)) {
                    return response()->json(['message' => 'Elige al menos un activo del alcance antes de iniciar.'], 422);
                }
                $audit->update(['status' => 'en_ejecucion', 'started_at' => $audit->started_at ?? now()]);
                $message = 'Auditoría en ejecución.';
                break;
            case 'enviar':
                $score = $this->audits->score($audit);
                if ($score['pending'] > 0 || $score['missing_evidence'] > 0) {
                    return response()->json(['message' => "Faltan {$score['pending']} controles por evaluar y {$score['missing_evidence']} sin evidencia. Complétalos antes de enviar a revisión."], 422);
                }
                if (trim((string) $audit->summary) === '') {
                    return response()->json(['message' => 'Escribe el resumen ejecutivo antes de enviar a revisión.'], 422);
                }
                $audit->update(['status' => 'en_revision', 'submitted_at' => now(), 'review_note' => null]);
                $notifier->send([$audit->reviewer_id], 'audit_update', "La auditoría {$audit->code} espera tu revisión", $link, $project, false, "audit:{$audit->id}:submitted:".now()->timestamp);
                $message = 'Enviada al revisor.';
                break;
            case 'devolver':
                if (mb_strlen(trim((string) ($data['note'] ?? ''))) < 10) {
                    return response()->json(['message' => 'Escribe qué hay que corregir (al menos 10 caracteres).', 'errors' => ['note' => ['Escribe qué hay que corregir.']]], 422);
                }
                $audit->update(['status' => 'en_ejecucion', 'review_note' => trim($data['note'])]);
                $notifier->send([$audit->auditor_id], 'audit_update', "El revisor devolvió la auditoría {$audit->code}", $link, $project, false, "audit:{$audit->id}:returned:".now()->timestamp);
                $message = 'Devuelta al auditor con tus observaciones.';
                break;
            case 'emitir':
                $report = $builder->issue($audit, $user);
                $audit->update(['status' => 'emitida']);
                $notifier->send(array_diff([...$team, ...($audit->visible_to_client ? $this->clientIds($project) : [])], [$user->id]), 'audit_update', "Se emitió el informe {$audit->code} (versión {$report->version})", $link, $project, false, "audit:{$audit->id}:issued:{$report->version}");
                $message = "Informe emitido (versión {$report->version}).";
                break;
            case 'corregir':
                $audit->update(['status' => 'en_ejecucion', 'review_note' => trim((string) ($data['note'] ?? '')) ?: 'Corrección del informe emitido: se emitirá una versión nueva.']);
                $notifier->send([$audit->auditor_id], 'audit_update', "La auditoría {$audit->code} se reabrió para corregir el informe", $link, $project, false, "audit:{$audit->id}:reopen:".now()->timestamp);
                $message = 'Reabierta para corrección. El informe actual sigue vigente hasta que emitas la versión nueva.';
                break;
            default: // revocar
                if (mb_strlen(trim((string) ($data['reason'] ?? ''))) < 10) {
                    return response()->json(['message' => 'Escribe el motivo de la revocación (al menos 10 caracteres).', 'errors' => ['reason' => ['Escribe el motivo.']]], 422);
                }
                $report = $audit->currentReport();
                $report?->update(['status' => 'revocado', 'revoked_at' => now(), 'revoke_reason' => trim($data['reason']), 'revoked_by' => $user->id]);
                $audit->update(['status' => 'revocada']);
                $notifier->send(array_diff([...$team, ...($audit->visible_to_client ? $this->clientIds($project) : [])], [$user->id]), 'audit_update', "Se revocó el informe {$audit->code}", $link, $project, false, "audit:{$audit->id}:revoked");
                $message = 'Informe revocado. La página de verificación ya muestra «Revocado».';
        }
        $log->record('audit.'.$action, "{$message} {$audit->code} ({$project->key})", $audit, null, array_filter(['nota' => $data['note'] ?? null, 'motivo' => $data['reason'] ?? null]) ?: null);
        Activities::log($project, null, 'audit.'.$action, "Auditoría {$audit->code}: {$message}");

        return response()->json(['message' => $message]);
    }

    public function download(Request $request, Audit $audit, int $report, AuditLogger $log): Response
    {
        $user = $request->user();
        $project = $this->projectOf($audit);
        if (! $this->isTeam($user, $audit, $project) && ! $this->isClient($user, $audit, $project)) {
            abort(response()->json(['message' => 'No encontramos esa auditoría.'], 404));
        }
        $model = AuditReport::where('audit_id', $audit->id)->find($report);
        if (! $model || ! Storage::disk('local')->exists($model->path)) {
            return response()->json(['message' => 'No encontramos ese informe.'], 404);
        }
        $log->record('audit.download', "Descargó el informe {$audit->code} versión {$model->version}", $audit);

        return response((string) Storage::disk('local')->get($model->path), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$audit->code.'-v'.$model->version.'.pdf"',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function comment(Request $request, Audit $audit, Notifier $notifier): JsonResponse
    {
        $user = $request->user();
        $project = $this->projectOf($audit);
        $team = $this->isTeam($user, $audit, $project);
        $client = $this->isClient($user, $audit, $project);
        if (! $team && ! $client) {
            abort(response()->json(['message' => 'No encontramos esa auditoría.'], 404));
        }
        if (! $this->projects->can($user, $project, 'comment')) {
            return $this->forbidden();
        }
        $data = $request->validate(['body' => ['required', 'string', 'max:3000']], ['body.required' => 'Escribe el comentario.']);
        AuditComment::create(['audit_id' => $audit->id, 'user_id' => $user->id, 'user_name' => $user->publicName(), 'body' => trim($data['body']), 'created_at' => now()]);
        $to = $client && ! $team ? [$audit->auditor_id, $audit->reviewer_id] : ($audit->visible_to_client ? $this->clientIds($project) : []);
        $notifier->send(array_diff($to, [$user->id]), 'audit_update', "{$user->name} comentó en la auditoría {$audit->code}", $client && ! $team ? "/auditorias/{$audit->id}" : "/portal/{$audit->id}", $project, false, "audit:{$audit->id}:comment:".now()->timestamp);

        return response()->json(['message' => 'Comentario enviado.', 'data' => $this->comments($audit)], 201);
    }

    // ───────────────────────── Portal del cliente ─────────────────────────

    public function portal(Request $request): JsonResponse
    {
        $user = $request->user();
        $projects = $this->projects->visibleQuery($user)->get()->filter(fn (Project $p) => $this->projects->can($user, $p, 'audit_portal'));
        $rows = Audit::with(['project:id,name,key', 'scopes.standard:id,code,name,version'])->whereIn('project_id', $projects->pluck('id')->all() ?: [0])->where('visible_to_client', true)->orderByDesc('code')->get()
            ->map(function (Audit $a) {
                $report = $a->currentReport();
                $open = $report ? $this->clientFindings($a) : collect();

                return [
                    'id' => $a->id, 'code' => $a->code, 'title' => $a->title, 'provider' => $a->provider_name, 'project' => $a->project?->name, 'status' => $a->status,
                    'progress' => $this->audits->progress($a),
                    'report' => $report ? $this->reportRow($report) : null,
                    'open_findings' => $open->count(),
                    'overdue' => $open->filter(fn ($f) => $f['due_on'] && $f['due_on'] < today()->toDateString())->count(),
                ];
            });

        // S31 (DN-13): informes de preparación y de calidad publicados a mano para el cliente.
        $published = ProjectReport::whereIn('project_id', $projects->pluck('id')->all() ?: [0])->whereNotNull('published_at')->where('status', 'vigente')->orderByDesc('published_at')->get()
            ->map(fn ($r) => ['id' => $r->id, 'project_key' => $projects->firstWhere('id', $r->project_id)?->key, 'kind' => $r->kind, 'title' => $r->snapshot['title'] ?? '', 'verdict' => $r->snapshot['verdict'] ?? '', 'warning' => $r->snapshot['warning'] ?? null, 'valid_until' => $r->valid_until->toDateString(), 'sha256' => $r->sha256, 'verify' => ReportBuilder::verifyUrl($r->token)])->values();

        return response()->json(['data' => ['audits' => $rows, 'reports' => $published, 'verdicts' => Audit::VERDICTS, 'statuses' => Audit::STATUSES]]);
    }

    public function portalShow(Request $request, Audit $audit): JsonResponse
    {
        $user = $request->user();
        $project = $this->projectOf($audit);
        if (! $this->isClient($user, $audit, $project)) {
            abort(response()->json(['message' => 'No encontramos esa auditoría.'], 404));
        }
        $report = $audit->currentReport();

        return response()->json(['data' => [
            'audit' => ['id' => $audit->id, 'code' => $audit->code, 'title' => $audit->title, 'provider' => $audit->provider_name, 'client' => $audit->client_name, 'status' => $audit->status, 'progress' => $this->audits->progress($audit)],
            'report' => $report ? $this->reportRow($report) : null,
            'findings' => $report ? $this->clientFindings($audit)->values() : [],
            'comments' => $this->comments($audit),
            'can_comment' => $this->projects->can($user, $project, 'comment'),
        ]]);
    }

    // ───────────────────────── Verificación pública ─────────────────────────

    /** Sin sesión (S11-5): solo emisor, cliente, fechas, dictamen, vigencia, estado y huella. */
    public function verify(string $token, OrgContext $context): JsonResponse
    {
        $report = preg_match('/^[A-Za-z0-9]{48}$/', $token) === 1 ? $context->runAsSystem(fn () => AuditReport::where('token', $token)->first()) : null;
        // S14-6: de una organización ya borrada queda solo lo que se muestra aquí.
        $record = ! $report && preg_match('/^[A-Za-z0-9]{48}$/', $token) === 1 ? DB::table('report_records')->where('token', $token)->value('data') : null;
        if ($record) {
            return response()->json(['data' => json_decode($record, true)]);
        }
        // S31 (PEN-03, CAL-02): también los informes de preparación para pentest y de calidad del proyecto.
        $projectReport = ! $report && preg_match('/^[A-Za-z0-9]{48}$/', $token) === 1 ? $context->runAsSystem(fn () => ProjectReport::where('token', $token)->first()) : null;
        if ($projectReport) {
            $p = $projectReport->snapshot;

            return response()->json(['data' => [
                'state' => $projectReport->publicState(), 'code' => strtoupper($projectReport->kind).'-'.$projectReport->id, 'issuer' => $p['issuer'] ?? '', 'client' => $p['project'] ?? '', 'title' => $p['title'] ?? '',
                'issued_at' => $projectReport->issued_at->toDateString(), 'valid_until' => $projectReport->valid_until->toDateString(),
                'verdict' => $projectReport->kind, 'verdict_label' => $p['verdict'] ?? '', 'warning' => $p['warning'] ?? null,
                'version' => 1, 'sha256' => $projectReport->sha256, 'revoked_at' => null, 'replaced_by' => null,
            ]]);
        }
        if (! $report) {
            return response()->json(['message' => 'No encontramos un informe con ese código. Revise que el enlace o el QR estén completos.'], 404);
        }
        $s = $report->snapshot;
        $newer = $report->status === 'reemplazado' ? $context->runAsSystem(fn () => AuditReport::where('audit_id', $report->audit_id)->where('version', '>', $report->version)->orderByDesc('version')->value('version')) : null;

        return response()->json(['data' => [
            'state' => $report->publicState(),
            'code' => $s['code'], 'issuer' => $s['issuer'], 'client' => $s['client'], 'title' => $s['title'],
            'issued_at' => $report->issued_at->toDateString(), 'valid_until' => $report->valid_until->toDateString(),
            'verdict' => $report->verdict, 'verdict_label' => Audit::VERDICTS[$report->verdict] ?? $report->verdict,
            'version' => $report->version, 'sha256' => $report->sha256,
            'revoked_at' => $report->revoked_at?->toDateString(), 'replaced_by' => $newer,
        ]]);
    }

    // ───────────────────────── Ayudantes ─────────────────────────

    private function projectOf(Audit $audit): Project
    {
        $project = Project::find($audit->project_id);
        if (! $project) {
            abort(response()->json(['message' => 'No encontramos esa auditoría.'], 404));
        }

        return $project;
    }

    private function mustSee(User $user, Project $project, string $permission): void
    {
        if (! $this->projects->can($user, $project, 'view')) {
            abort(response()->json(['message' => 'No encontramos ese proyecto.'], 404));
        }
        if (! $this->projects->can($user, $project, $permission)) {
            abort(response()->json(['message' => 'No tienes permiso para auditar en este proyecto.'], 403));
        }
    }

    private function isTeam(User $user, Audit $audit, Project $project): bool
    {
        return $this->projects->can($user, $project, 'audit_perform') || $this->projects->can($user, $project, 'audit_issue');
    }

    private function isClient(User $user, Audit $audit, Project $project): bool
    {
        return $audit->visible_to_client && $this->projects->can($user, $project, 'audit_portal');
    }

    /** Quien no es del equipo no sabe que la auditoría existe. */
    private function mustBeTeam(User $user, Audit $audit, Project $project): void
    {
        if (! $this->isTeam($user, $audit, $project)) {
            abort(response()->json(['message' => 'No encontramos esa auditoría.'], 404));
        }
    }

    private function canPerform(User $user, Audit $audit, Project $project): bool
    {
        return $user->id !== $audit->reviewer_id && $this->projects->can($user, $project, 'audit_perform');
    }

    private function canIssue(User $user, Audit $audit, Project $project): bool
    {
        return $user->id === $audit->reviewer_id && $user->id !== $audit->auditor_id && $this->projects->can($user, $project, 'audit_issue');
    }

    private function forbidden(): JsonResponse
    {
        return response()->json(['message' => 'No tienes permiso para hacer esto en la auditoría.'], 403);
    }

    private function checkMfa(User $user, ?string $code, MfaService $mfa, AuditLogger $log, Audit $audit): ?JsonResponse
    {
        if ($user->mfa?->enabled_at === null) {
            return response()->json(['message' => 'Para firmar el informe activa el segundo factor en Mi cuenta.', 'errors' => ['code' => ['Activa el segundo factor en Mi cuenta.']]], 422);
        }
        if (! $code || ! $mfa->verifyLogin($user, $code)) {
            $log->record('audit.mfa_failed', "Código de segundo factor incorrecto en la auditoría {$audit->code}", $audit);

            return response()->json(['message' => 'El código del segundo factor no es correcto.', 'errors' => ['code' => ['El código no es correcto o ya se usó.']]], 422);
        }

        return null;
    }

    /** El auditor necesita «Auditar»; el revisor, «Emitir informes»; y no pueden ser la misma persona. */
    private function checkPeople(Project $project, int $auditorId, int $reviewerId): void
    {
        if ($auditorId === $reviewerId) {
            abort(response()->json(['message' => 'El revisor no puede ser el auditor de la misma auditoría.', 'errors' => ['reviewer_id' => ['Elige otra persona como revisor.']]], 422));
        }
        $auditor = User::find($auditorId);
        $reviewer = User::find($reviewerId);
        if ($auditor?->is_platform_admin || $reviewer?->is_platform_admin) {
            abort(response()->json(['message' => 'Un superadministrador no puede ser auditor ni revisor de una auditoría.', 'errors' => [$auditor?->is_platform_admin ? 'auditor_id' : 'reviewer_id' => ['Elige a alguien de la organización.']]], 422));
        }
        if (! $auditor || ! $this->projects->can($auditor, $project, 'audit_perform')) {
            abort(response()->json(['message' => 'El auditor debe tener el permiso «Auditar» en el proyecto.', 'errors' => ['auditor_id' => ['Elige a alguien con el rol Auditor.']]], 422));
        }
        if (! $reviewer || ! $this->projects->can($reviewer, $project, 'audit_issue')) {
            abort(response()->json(['message' => 'El revisor debe tener el permiso «Emitir informes» en el proyecto.', 'errors' => ['reviewer_id' => ['Elige a alguien con el rol Revisor de auditoría.']]], 422));
        }
    }

    /** @param  array<string, mixed>  $data */
    private function applyScope(Audit $audit, array $data, Project $project): void
    {
        if (array_key_exists('asset_ids', $data)) {
            $ids = SecAsset::where('project_id', $project->id)->whereIn('id', array_map('intval', $data['asset_ids'] ?? []))->pluck('id')->all();
            $audit->asset_ids = array_values($ids);
        }
        if (array_key_exists('version_id', $data)) {
            $audit->version_id = ! empty($data['version_id']) ? Version::where('project_id', $project->id)->whereKey($data['version_id'])->value('id') : null;
        }
        $audit->save();
        if (array_key_exists('standards', $data)) {
            $wanted = collect($data['standards'] ?? [])->keyBy(fn ($s) => (int) $s['id']);
            $valid = AuditStandard::whereIn('id', $wanted->keys()->all() ?: [0])->get();
            AuditStandardScope::where('audit_id', $audit->id)->whereNotIn('standard_id', $valid->pluck('id')->all() ?: [0])->delete();
            foreach ($valid as $std) {
                $level = $std->has_levels ? max(1, min(3, (int) ($wanted[$std->id]['level'] ?? 1))) : null;
                AuditStandardScope::updateOrCreate(['audit_id' => $audit->id, 'standard_id' => $std->id], ['level' => $level]);
            }
            // Resultados de controles que salieron del alcance no cuentan; se quitan.
            $audit->unsetRelation('scopes');
            $keep = $this->audits->controls($audit)->pluck('id')->all();
            AuditResult::where('audit_id', $audit->id)->whereNotIn('control_id', $keep ?: [0])->delete();
        }
    }

    /** @return array<string, mixed> */
    private function rules(bool $creating): array
    {
        $req = $creating ? 'required' : 'sometimes';

        return [
            'project_id' => [$creating ? 'required' : 'prohibited', 'integer'],
            'title' => [$req, 'string', 'max:200'],
            'client_name' => [$req, 'string', 'max:200'],
            'provider_name' => ['nullable', 'string', 'max:200'],
            'auditor_id' => [$req, 'integer'],
            'reviewer_id' => [$req, 'integer'],
            'standards' => [$creating ? 'required' : 'sometimes', 'array', 'min:1', 'max:12'],
            'standards.*.id' => ['required', 'integer'],
            'standards.*.level' => ['nullable', 'integer', 'between:1,3'],
            'asset_ids' => ['sometimes', 'array', 'max:50'],
            'asset_ids.*' => ['integer'],
            'version_id' => ['nullable', 'integer'],
            'scope' => ['nullable', 'string', 'max:5000'],
            'out_of_scope' => ['nullable', 'string', 'max:5000'],
            'summary' => ['nullable', 'string', 'max:10000'],
            'visible_to_client' => ['sometimes', 'boolean'],
        ];
    }

    /** @return array<string, string> */
    private function messages(): array
    {
        return ['standards.required' => 'Elige al menos una norma.', 'standards.min' => 'Elige al menos una norma.', 'title.required' => 'Escribe el título.', 'client_name.required' => 'Escribe el cliente.'];
    }

    /** @return array<string, mixed> */
    private function options(Project $project): array
    {
        $members = ProjectMember::with('user:id,name,is_platform_admin')->where('project_id', $project->id)->get()->pluck('user')->filter();
        $admins = User::whereIn('id', Membership::where('status', 'activa')->whereHas('role', fn ($q) => $q->where('key', 'admin'))->select('user_id'))->get(['id', 'name', 'is_platform_admin']);
        // Los superadministradores administran la instalación: no auditan ni revisan auditorías de las organizaciones.
        $people = $members->merge($admins)->unique('id')->reject(fn (User $u) => $u->is_platform_admin)->values();

        return [
            'auditors' => $people->filter(fn (User $u) => $this->projects->can($u, $project, 'audit_perform'))->map(fn (User $u) => ['id' => $u->id, 'name' => $u->name])->values(),
            'reviewers' => $people->filter(fn (User $u) => $this->projects->can($u, $project, 'audit_issue'))->map(fn (User $u) => ['id' => $u->id, 'name' => $u->name])->values(),
            'assets' => SecAsset::where('project_id', $project->id)->where('active', true)->orderBy('name')->get(['id', 'name', 'kind']),
            'versions' => Version::where('project_id', $project->id)->orderByDesc('id')->get(['id', 'name', 'status']),
        ];
    }

    /** @return list<int> */
    private function clientIds(Project $project): array
    {
        return ProjectMember::with('user')->where('project_id', $project->id)->get()->filter(fn ($m) => $m->user && $this->projects->can($m->user, $project, 'audit_portal') && ! $this->projects->can($m->user, $project, 'audit_perform'))->pluck('user_id')->all();
    }

    /** @return array<string, mixed> */
    private function summaryRow(Audit $a, ?array $computed = null): array
    {
        $report = $a->currentReport();
        $score = in_array($a->status, ['emitida', 'revocada'], true) && $report ? ['total' => $report->score, 'verdict' => $report->verdict] : ($computed ?? $this->audits->score($a));

        return [
            'id' => $a->id, 'code' => $a->code, 'title' => $a->title, 'client_name' => $a->client_name, 'provider_name' => $a->provider_name,
            'project' => $a->project ? ['id' => $a->project->id, 'name' => $a->project->name, 'key' => $a->project->key] : null,
            'auditor' => $a->auditor?->name, 'reviewer' => $a->reviewer?->name,
            'standards_label' => $a->scopes->map(fn ($s) => $s->standard->code === 'ASVS5' ? 'ASVS 5.0'.($s->level ? " N{$s->level}" : '') : (self::SHORT[$s->standard->code] ?? $s->standard->name))->implode(', '),
            'status' => $a->status, 'score' => $score['total'], 'verdict' => in_array($a->status, ['emitida', 'revocada'], true) ? $score['verdict'] : null,
            'valid_until' => $report?->valid_until?->toDateString(), 'revoked_at' => $report?->revoked_at?->toDateString(), 'report_state' => $report?->publicState(),
        ];
    }

    /** @return array<string, mixed> */
    private function reportRow(AuditReport $r): array
    {
        return [
            'id' => $r->id, 'version' => $r->version, 'status' => $r->status, 'state' => $r->publicState(), 'sha256' => $r->sha256, 'score' => $r->score, 'verdict' => $r->verdict,
            'issued_at' => $r->issued_at->toIso8601String(), 'issued_by' => $r->issued_by_name, 'valid_until' => $r->valid_until->toDateString(),
            'revoked_at' => $r->revoked_at?->toIso8601String(), 'revoke_reason' => $r->revoke_reason, 'verify_url' => ReportBuilder::verifyUrl($r->token), 'auditor' => $r->snapshot['auditor'] ?? null,
        ];
    }

    /** Hallazgos abiertos del informe para el cliente: sin código, archivo, línea ni fragmento (S11-6). */
    private function clientFindings(Audit $audit)
    {
        return $this->audits->findings($audit)->filter(fn (Finding $f) => $f->included && $f->isOpen())->map(fn (Finding $f) => [
            'id' => $f->id, 'title' => $f->title, 'priority' => $f->priority, 'status' => $f->status, 'due_on' => $f->due_on?->toDateString(),
        ])->values();
    }

    /** @return list<array<string, mixed>> */
    private function comments(Audit $audit): array
    {
        return AuditComment::where('audit_id', $audit->id)->orderBy('id')->limit(300)->get()->map(fn (AuditComment $c) => ['id' => $c->id, 'who' => $c->user_name, 'body' => $c->body, 'at' => $c->created_at->toIso8601String()])->all();
    }
}

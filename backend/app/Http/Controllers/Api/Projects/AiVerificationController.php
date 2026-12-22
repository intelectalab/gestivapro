<?php

namespace App\Http\Controllers\Api\Projects;

use App\Models\AiProvider;
use App\Models\AiReviewer;
use App\Models\AiVerification;
use App\Models\AiVerificationFinding;
use App\Models\AiVerificationItem;
use App\Models\Finding;
use App\Models\Issue;
use App\Models\IssueType;
use App\Models\Project;
use App\Models\QaTestCase;
use App\Models\ScanJob;
use App\Models\SecAsset;
use App\Models\Sprint;
use App\Models\Version;
use App\Models\WorkflowState;
use App\Support\Ai\CrossReview;
use App\Support\Ai\EvalProfiles;
use App\Support\Ai\Independence;
use App\Support\Ai\ReviewerRules;
use App\Support\Ai\ReviewScope;
use App\Support\Ai\RunControl;
use App\Support\Ai\Supervisor;
use App\Support\Ai\Verification;
use App\Support\Audit\AuditLogger;
use App\Support\Kits\KitProgress;
use App\Support\Kits\KitReport;
use App\Support\Projects\IssueService;
use App\Support\Reports\RunReport;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

/**
 * S37 · Proyecto › Verificación IA. Ver: «Ver código y ciclo» (el resultado cita código). Verificar avance: líder, QA,
 * Seguridad o quien aprueba entregas (D-37-2). Revisión completa: solo quien administra el proyecto.
 * S38-5 · Revisión de hallazgos: la ve quien ve la seguridad del proyecto, la corren el líder, QA o Seguridad y decide sobre sus
 * observaciones quien atiende hallazgos. La verificación cruzada usa el «Segundo revisor» de Configuración › IA.
 */
class AiVerificationController extends ProjectBaseController
{
    public function index(Request $request, Project $project, KitProgress $kit): JsonResponse
    {
        $this->authorizeProject($project, 'code_view');
        $user = $request->user();
        $generators = Independence::generators($project->id);
        $provider = AiProvider::where('usage', 'supervisor')->first();
        $secView = $this->projects->can($user, $project, 'sec_view');
        $runs = AiVerification::with('requester:id,name')->where('project_id', $project->id)
            ->when(! $secView, fn ($q) => $q->where('kind', '!=', 'hallazgos'))->orderByDesc('id')->limit(20)->get();

        return response()->json(['data' => [
            'runs' => $runs->map(fn (AiVerification $v) => $this->runRow($v))->values(),
            'versions' => Version::where('project_id', $project->id)->orderByDesc('id')->get(['id', 'name', 'status']),
            'sprints' => Sprint::where('project_id', $project->id)->orderByDesc('id')->limit(20)->get(['id', 'name', 'status']),
            'assets' => SecAsset::where('project_id', $project->id)->whereIn('kind', ['repo', 'zip'])->where('active', true)->orderBy('name')->get(['id', 'name', 'kind']),
            'ai' => ['ready' => (bool) $provider?->ready() && (bool) $provider?->policy_accepted_at, 'provider' => $provider?->provider, 'model' => $provider?->model,
                // S47 (IAJ-01): las IA del mismo proveedor que la del programador no se pueden elegir, con su motivo.
                'generators' => $generators,
                'main_excluded' => $provider ? Independence::excludes($generators, (string) $provider->provider, $provider->model) : false,
                'reviewers' => AiReviewer::orderBy('id')->get()->filter(fn (AiReviewer $r) => $r->ready())->map(fn (AiReviewer $r) => $r->label() + [
                    'excluded' => Independence::excludes($generators, (string) $r->provider, $r->model),
                    'reason' => Independence::excludes($generators, (string) $r->provider, $r->model) ? Independence::reason((string) $r->provider, $r->model) : null,
                ])->values(),
                // D-OIA-1 y D-OIA-2: cuántas otras IA pide el Administrador y cuáles vienen marcadas.
                'rules' => array_intersect_key(app(ReviewerRules::class)->get(), array_flip(['min_per_run', 'max_per_run', 'defaults']))],
            // S47 (KIT-04): historias vigentes del kit, sus versiones y si hay un runner que busque la evidencia.
            'kit' => ['stories' => Issue::where('project_id', $project->id)->whereNotNull('kit_code')->where('kit_status', 'vigente')->count(), 'versions' => $kit->versions($project), 'runner' => $kit->runnerAsset($project) !== null],
            'open_findings' => $secView ? Finding::where('project_id', $project->id)->whereIn('status', Finding::OPEN)->selectRaw('severity, count(*) as n')->groupBy('severity')->pluck('n', 'severity')->map(fn ($n) => (int) $n) : [],
            'can' => ['progress' => $this->canProgress($project), 'full' => ! $project->isArchived() && $this->projects->can($user, $project, 'manage'),
                'findings' => $this->canFindings($project), 'triage' => ! $project->isArchived() && $this->projects->can($user, $project, 'sec_triage')],
        ]]);
    }

    public function estimate(Request $request, Project $project, Verification $verification, KitProgress $kit): JsonResponse
    {
        $kind = $this->kind($request, $project);
        try {
            $this->assertIndependent($project, Verification::reviewers($this->reviewerIds($request)));
            $this->assertReviewerCount($project, $kind, $this->reviewerIds($request));
            $data = match ($kind) {
                'completa' => $verification->estimateFull($project, $this->asset($project, (int) $request->input('scope.asset_id')), (array) $request->input('scope.folders', []), Verification::reviewers($this->reviewerIds($request)), $this->mode($request), (array) $request->input('scope', [])),
                'hallazgos' => $verification->estimateFindings($project, $this->findingsScope($request)),
                'kit' => $this->estimateKit($project, $request, $kit),
                default => $verification->estimateProgress($project, $this->progressScope($request, $project)),
            };
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['data' => $data]);
    }

    public function store(Request $request, Project $project, Verification $verification): JsonResponse
    {
        $kind = $this->kind($request, $project);
        $request->validate(['confirm' => ['accepted']], ['confirm.accepted' => 'Confirma la estimación antes de correr la verificación.']);
        $request->validate(['scope.note' => ['nullable', 'string', 'max:'.Verification::MAX_NOTE]], ['scope.note.max' => 'El enfoque puede tener hasta '.Verification::MAX_NOTE.' caracteres.']);
        $scope = match ($kind) {
            'completa' => ['asset_id' => (int) $request->input('scope.asset_id'), 'folders' => array_values(array_map('strval', (array) $request->input('scope.folders', []))),
                'focus' => $request->input('scope.focus') === 'pantallas' ? 'pantallas' : 'codigo', 'reviewers' => $this->reviewerIds($request), 'mode' => $this->mode($request),
                'note' => trim((string) $request->input('scope.note', '')) ?: null] + ReviewScope::from((array) $request->input('scope', []))->toArray(),
            'hallazgos' => $this->findingsScope($request),
            'kit' => $this->kitScope($request),
            default => $this->progressScope($request, $project),
        };
        try {
            $this->assertReviewerCount($project, $kind, (array) ($scope['reviewers'] ?? []));
            $run = $verification->start($project, $kind, $scope, $request->user());
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['data' => $this->runRow($run), 'message' => match ($kind) {
            'completa' => ($run->scope['economic'] ?? false)
                ? 'Revisión en cola en modo económico: va de 10 en 10 partes. Un análisis grande puede tardar 1 o 2 horas, y hasta 24. Puedes cerrar esta pantalla.'
                : 'Revisión completa en cola: la toma un runner de código y cada parte se revisa en segundo plano.',
            'hallazgos' => 'Revisión de hallazgos en curso: cada grupo se revisa en segundo plano. Puedes cerrar esta pantalla.',
            'kit' => ($run->scope['evidence'] ?? null) === 'runner'
                ? 'Avance del kit en cola: un runner de código busca la evidencia de cada historia y la IA las revisa en segundo plano.'
                : 'Avance del kit en curso con los commits y PR vinculados: cada historia se revisa en segundo plano.',
            default => 'Verificación en curso: cada incidencia se revisa en segundo plano. Puedes cerrar esta pantalla.',
        }], 201);
    }

    public function show(Project $project, int $verification, KitReport $report): JsonResponse
    {
        $this->authorizeProject($project, 'code_view');
        $run = AiVerification::with('requester:id,name')->where('project_id', $project->id)->findOrFail($verification);
        $kitInfo = $run->kind === 'kit' ? $report->issueInfo($project) : [];
        if ($run->kind === 'hallazgos') {
            $this->authorizeProject($project, 'sec_view');
        }
        $items = AiVerificationItem::with(['issue:id,number,title,status_id,kit_code,version_id,parent_id,priority', 'issue.status:id,name,category'])->where('verification_id', $run->id)->orderBy('id')->get();
        $findings = AiVerificationFinding::with('finding:id,title,status,severity')->where('verification_id', $run->id)->orderByRaw("case severity when 'critica' then 0 when 'alta' then 1 when 'media' then 2 else 3 end")->orderBy('id')->get();
        $job = $run->scan_job_id ? ScanJob::find($run->scan_job_id, ['id', 'status', 'error', 'log']) : null;

        return response()->json(['data' => $this->runRow($run) + [
            'items' => $items->map(fn (AiVerificationItem $i) => [
                'id' => $i->id, 'verdict' => $i->verdict, 'criteria' => $i->criteria ?? [], 'note' => $i->note, 'review' => $i->review,
                'issue' => $i->issue ? ['number' => $i->issue->number, 'key' => "{$project->key}-{$i->issue->number}", 'title' => $i->issue->title, 'status' => $i->issue->status?->name, 'done' => $i->issue->status?->category === 'terminado'] : null,
            ] + ($run->kind === 'kit' ? $report->itemExtras($i, $kitInfo) : []))->values(),
            // S47 (KIT-04): resumen por versión y por épica, y comparación con la corrida anterior.
            'kit' => $run->kind === 'kit' ? $report->summary($run) : null,
            'findings' => $findings->map(fn (AiVerificationFinding $f) => $f->only(['id', 'part', 'kind', 'severity', 'certainty', 'requirement', 'file', 'line', 'evidence', 'reproduction', 'suggested_test', 'status', 'decision_note', 'issue_id', 'case_id', 'finding_id', 'ai_verdict', 'consensus'])
                + $this->opinions($f)
                + ['finding' => $f->finding ? ['id' => $f->finding->id, 'title' => $f->finding->title, 'status' => $f->finding->status, 'severity' => $f->finding->severity] : null])->values(),
            'job' => $job ? ['id' => $job->id, 'status' => $job->status, 'error' => $job->error, 'log' => array_slice(explode("\n", (string) $job->log), -15)] : null,
        ]]);
    }

    /** D-TAR: en pausa. Lo revisado se conserva; reanudar sigue con lo que falta. */
    public function pause(Request $request, Project $project, int $verification, RunControl $control, AuditLogger $audit): JsonResponse
    {
        return $this->control($project, $verification, function (AiVerification $run) use ($request, $project, $control, $audit): string {
            $control->pause($run, $request->user());
            $audit->record('ai.verification_pause', "Puso en pausa un análisis con IA de {$project->key}", $run);

            return 'En pausa: lo revisado se conserva. Al reanudar solo se paga lo que falta.';
        });
    }

    /** Detiene un análisis para siempre. Lo que la IA ya respondió queda en el resultado. */
    public function cancel(Request $request, Project $project, int $verification, RunControl $control, AuditLogger $audit): JsonResponse
    {
        return $this->control($project, $verification, function (AiVerification $run) use ($request, $project, $control, $audit): string {
            $control->stop($run, $request->user());
            $audit->record('ai.verification_cancel', "Detuvo una verificación con IA de {$project->key}", $run);

            return 'Análisis detenido. Lo ya revisado se conserva.';
        });
    }

    /** S48 (IAJ-03) y D-TAR: sigue con lo que faltaba de un análisis en pausa o detenido por el tope de IA. */
    public function resume(Request $request, Project $project, int $verification, Verification $service, AuditLogger $audit): JsonResponse
    {
        return $this->control($project, $verification, function (AiVerification $run) use ($request, $project, $service, $audit): string {
            $why = $run->status === 'en_tope' ? 'detenida por el tope' : 'que estaba en pausa';
            $service->resume($run, $request->user());
            $audit->record('ai.verification_resume', "Reanudó una verificación con IA de {$project->key} {$why}", $run);

            return 'Reanudada: sigue con lo que faltaba revisar.';
        });
    }

    /** D-TAR: elimina un análisis detenido o fallido. El consumo y la bitácora se conservan. */
    public function destroy(Project $project, int $verification, RunControl $control, AuditLogger $audit): JsonResponse
    {
        $this->authorizeChange($project, 'manage');
        $run = AiVerification::where('project_id', $project->id)->findOrFail($verification);
        try {
            $count = $control->delete($run);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
        $audit->record('ai.verification_delete', "Eliminó el análisis con IA #{$run->id} de {$project->key} (".Verification::label($run->kind, (array) $run->scope).", {$count['findings']} observaciones)", $run, ['status' => $run->status, 'tokens' => $run->tokens_used, 'parts' => $count['parts'], 'findings' => $count['findings']]);

        return response()->json(['message' => 'Análisis eliminado. El consumo y la bitácora se conservan.']);
    }

    /**
     * Pausar, reanudar y detener piden el mismo permiso que correr ese análisis.
     *
     * @param  callable(AiVerification): string  $action
     */
    private function control(Project $project, int $verification, callable $action): JsonResponse
    {
        $run = AiVerification::where('project_id', $project->id)->findOrFail($verification);
        match ($run->kind) {
            'completa' => $this->authorizeChange($project, 'manage'),
            'hallazgos' => $this->authorizeFindingsRun($project),
            default => $this->authorizeProgressRun($project),
        };
        try {
            return response()->json(['message' => $action($run)]);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    /** B: «Revisado, está bien» o «Reabrir» (la incidencia vuelve a un estado en curso, con las reglas del flujo). */
    public function reviewItem(Request $request, Project $project, int $item, IssueService $issues, AuditLogger $audit): JsonResponse
    {
        $this->authorizeProgressRun($project);
        $row = AiVerificationItem::whereHas('verification', fn ($q) => $q->where('project_id', $project->id)->whereIn('kind', ['avance', 'kit']))->findOrFail($item);
        $data = $request->validate(['action' => ['required', Rule::in(['revisado', 'reabrir'])], 'note' => ['nullable', 'string', 'max:2000']]);
        if ($data['action'] === 'reabrir') {
            $issue = Issue::with('project')->where('project_id', $project->id)->findOrFail($row->issue_id);
            $this->authorizeIssueEdit($project, $issue);
            $state = WorkflowState::where('project_id', $project->id)->where('category', 'en_curso')->orderBy('position')->first()
                ?? WorkflowState::where('project_id', $project->id)->where('category', 'pendiente')->orderBy('position')->first();
            if (! $state) {
                return response()->json(['message' => 'El flujo del proyecto no tiene un estado «en curso» al que volver.'], 422);
            }
            try {
                $issues->update($issue, ['status_id' => $state->id], $request->user());
            } catch (ValidationException $e) {
                return response()->json(['message' => collect($e->errors())->flatten()->first() ?? 'No se pudo reabrir.'], 422);
            }
        }
        $row->forceFill(['review' => $data['action'] === 'reabrir' ? 'reabierta' : 'revisado', 'reviewed_by' => $request->user()->id, 'reviewed_at' => now(),
            'note' => trim(($row->note ? $row->note."\n" : '').(! empty($data['note']) ? 'Revisión: '.$data['note'] : '')) ?: $row->note])->save();
        $audit->record('ai.verification_review', ($data['action'] === 'reabrir' ? 'Reabrió' : 'Marcó como revisada')." una incidencia tras la verificación con IA en {$project->key}", $row);

        return response()->json(['message' => $data['action'] === 'reabrir' ? 'Incidencia reabierta.' : 'Marcada como revisada.']);
    }

    /**
     * S47 (KIT-04, RN-232): la persona dice si está «De acuerdo» o «No de acuerdo» con el veredicto de la IA sobre una
     * historia del kit. «No de acuerdo» pide una nota. El estado de la incidencia no cambia.
     */
    public function agreeItem(Request $request, Project $project, int $item, AuditLogger $audit): JsonResponse
    {
        $this->authorizeProgressRun($project);
        $row = AiVerificationItem::with('issue:id,kit_code')->whereHas('verification', fn ($q) => $q->where('project_id', $project->id)->where('kind', 'kit'))->findOrFail($item);
        if (! in_array($row->verdict, ['cumple', 'parcial', 'no_visto', 'sin_evidencia'], true)) {
            return response()->json(['message' => 'Esta historia todavía no tiene un veredicto de la IA.'], 422);
        }
        $data = $request->validate([
            'agreement' => ['required', Rule::in(['de_acuerdo', 'desacuerdo'])],
            'note' => ['nullable', 'required_if:agreement,desacuerdo', 'string', 'min:5', 'max:2000'],
        ], ['note.required_if' => 'Escribe por qué no estás de acuerdo (por ejemplo, dónde está lo que la IA no vio).', 'note.min' => 'La nota debe tener al menos 5 caracteres.']);
        $row->forceFill(['agreement' => $data['agreement'], 'agreement_note' => $data['note'] ?? null, 'agreement_by' => $request->user()->id, 'agreement_at' => now()])->save();
        $audit->record('ai.kit_agreement', ($data['agreement'] === 'de_acuerdo' ? 'De acuerdo' : 'No de acuerdo')." con el avance del kit de {$row->issue?->kit_code} en {$project->key}", $row, null, ['note' => $data['note'] ?? null]);

        return response()->json(['message' => $data['agreement'] === 'de_acuerdo' ? 'Marcada «De acuerdo».' : 'Marcada «No de acuerdo» con tu nota.']);
    }

    /** S47 (KIT-05): informe del avance del kit en Excel o PDF (queda en la bitácora). */
    public function kitReport(Request $request, Project $project, int $verification, string $format, KitReport $report, AuditLogger $audit): Response
    {
        $this->authorizeProject($project, 'code_view');
        $run = AiVerification::where('project_id', $project->id)->where('kind', 'kit')->findOrFail($verification);
        if ($run->status !== 'terminado') {
            return response()->json(['message' => 'El informe sale cuando el avance del kit termina.'], 422);
        }
        $name = "avance-kit-{$project->key}-{$run->id}";
        if ($format === 'xlsx') {
            $data = $report->xlsx($run);
            $audit->record('ai.kit_report', "Descargó el informe de avance del kit de {$project->key} (Excel)", $run);

            return response($data, 200, ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'Content-Disposition' => "attachment; filename=\"{$name}.xlsx\""]);
        }
        [$pdf, $sha] = $report->pdf($run, $request->user());
        $audit->record('ai.kit_report', "Descargó el informe de avance del kit de {$project->key} (PDF, SHA-256 {$sha})", $run, null, ['sha256' => $sha]);

        return response($pdf, 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => "attachment; filename=\"{$name}.pdf\"", 'X-Report-Sha256' => $sha]);
    }

    /**
     * PDF del resultado de un análisis con IA para mandarlo al encargado (queda en la bitácora con su huella).
     * Lo descarga quien puede ver ese resultado; el avance del kit tiene su propio informe.
     */
    public function runReport(Request $request, Project $project, int $verification, RunReport $report, AuditLogger $audit): Response
    {
        $this->authorizeProject($project, 'code_view');
        $run = AiVerification::where('project_id', $project->id)->whereIn('kind', RunReport::AI_KINDS)->findOrFail($verification);
        if ($run->kind === 'hallazgos') {
            $this->authorizeProject($project, 'sec_view');
        }
        if (! in_array($run->status, RunReport::AI_READY, true)) {
            return response()->json(['message' => 'El PDF sale cuando el análisis termina (o se detiene por el tope).'], 422);
        }
        $files = RunReport::aiFiles($run);
        $part = (int) ($request->validate(['parte' => ['nullable', 'integer', 'min:1', "max:{$files}"]])['parte'] ?? 1);
        [$pdf, $sha] = $report->ai($run, $request->user(), $part);
        $audit->record('ai.run_report', "Descargó el PDF del análisis con IA #{$run->id} de {$project->key}".($files > 1 ? ", parte {$part} de {$files}" : '')." (SHA-256 {$sha})", $run, null, ['sha256' => $sha]);

        return response($pdf, 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'attachment; filename="'.RunReport::fileName("analisis-ia-{$project->key}-{$run->id}", $part, $files).'"', 'X-Report-Sha256' => $sha]);
    }

    /** A: confirmar (con nota) o descartar (con motivo) una observación. */
    public function decideFinding(Request $request, Project $project, int $finding, AuditLogger $audit): JsonResponse
    {
        $row = $this->finding($project, $finding);
        $this->authorizeChange($project, $row->verification?->kind === 'hallazgos' ? 'sec_triage' : 'manage');
        $data = $request->validate(['action' => ['required', Rule::in(['confirmar', 'descartar'])], 'note' => ['required', 'string', 'min:5', 'max:2000']], ['note.required' => 'Escribe una nota o el motivo.']);
        $row->forceFill(['status' => $data['action'] === 'confirmar' ? 'confirmada' : 'descartada', 'decided_by' => $request->user()->id, 'decision_note' => $data['note']])->save();
        $audit->record('ai.verification_finding', ($data['action'] === 'confirmar' ? 'Confirmó' : 'Descartó').' una observación de la '.mb_strtolower(Verification::label($row->verification?->kind ?? 'completa', (array) ($row->verification?->scope ?? [])))." ({$row->severity}) en {$project->key}", $row, null, ['note' => $data['note']]);

        return response()->json(['message' => $data['action'] === 'confirmar' ? 'Observación confirmada.' : 'Observación descartada.']);
    }

    /** A: convertir una observación en incidencia o en caso de prueba (borrador). */
    public function convertFinding(Request $request, Project $project, int $finding, string $to, IssueService $issues): JsonResponse
    {
        $row = $this->finding($project, $finding);
        $this->authorizeChange($project, $to === 'caso' ? 'test_manage' : ($row->verification?->kind === 'hallazgos' ? 'sec_triage' : 'manage'));
        if ($row->verification?->kind === 'hallazgos') {
            $this->authorizeProject($project, 'sec_view');
        }
        if ($to === 'incidencia') {
            if ($row->issue_id) {
                return response()->json(['message' => 'Esta observación ya tiene incidencia.'], 422);
            }
            $type = IssueType::where('key', 'bug')->first() ?? IssueType::orderBy('id')->firstOrFail();
            $issue = $issues->create($project, [
                'type_id' => $type->id,
                'title' => Str::limit('Revisión IA: '.($row->requirement ?: Str::limit((string) $row->evidence, 80, '')), 200, ''),
                'description' => $row->verification?->kind === 'hallazgos'
                    ? "Revisión de hallazgos con IA: la IA opina que el hallazgo #{$row->finding_id} es «{$row->ai_verdict}» (certeza {$row->certainty}). El detalle está en Seguridad › Hallazgos y en Verificación IA (solo quien ve la seguridad del proyecto)."
                    : "Observación de la revisión completa con IA ({$row->severity}, certeza {$row->certainty})".($row->file ? " en {$row->file}".($row->line ? ":{$row->line}" : '') : '').".\n\n**Evidencia:** {$row->evidence}\n\n".($row->reproduction ? "**Cómo comprobarlo:** {$row->reproduction}\n\n" : '').($row->suggested_test ? "**Prueba sugerida:** {$row->suggested_test}" : ''),
                'priority' => in_array($row->severity, ['critica', 'alta'], true) ? $row->severity : 'media',
            ], $request->user());
            $row->forceFill(['issue_id' => $issue->id])->save();

            return response()->json(['data' => ['number' => $issue->number], 'message' => "Incidencia {$project->key}-{$issue->number} creada."], 201);
        }
        if ($row->case_id) {
            return response()->json(['message' => 'Esta observación ya tiene caso de prueba.'], 422);
        }
        $case = new QaTestCase(['project_id' => $project->id, 'title' => Str::limit('Comprobar: '.($row->requirement ?: Str::limit((string) $row->evidence, 80, '')), 250, ''), 'kind' => 'manual',
            'steps' => $row->reproduction, 'expected' => $row->suggested_test, 'status' => 'borrador', 'origin' => 'ia', 'created_by' => $request->user()->id]);
        $case->org_id = $project->org_id;
        $case->save();
        $row->forceFill(['case_id' => $case->id])->save();

        return response()->json(['message' => 'Caso de prueba creado en borrador: cuenta cuando alguien con «Gestionar pruebas» lo apruebe.'], 201);
    }

    // ———————————————————————————————————————— apoyo

    private function kind(Request $request, Project $project): string
    {
        $kind = (string) $request->validate(['kind' => ['required', Rule::in(AiVerification::KINDS)]])['kind'];
        match ($kind) {
            'completa' => $this->authorizeChange($project, 'manage'),
            'hallazgos' => $this->authorizeFindingsRun($project),
            default => $this->authorizeProgressRun($project),
        };

        return $kind;
    }

    private function canProgress(Project $project): bool
    {
        $user = request()->user();

        return ! $project->isArchived() && collect(['ai_supervisor', 'manage', 'delivery_approve'])->contains(fn ($p) => $this->projects->can($user, $project, $p));
    }

    /** S38-5: revisar hallazgos con IA (gasta tokens): quien lanza escaneos y además lidera, es QA o es Seguridad. */
    private function canFindings(Project $project): bool
    {
        $user = request()->user();

        return ! $project->isArchived() && $this->projects->can($user, $project, 'sec_scan')
            && collect(['manage', 'ai_supervisor', 'sec_manage'])->contains(fn ($p) => $this->projects->can($user, $project, $p));
    }

    private function authorizeFindingsRun(Project $project): void
    {
        $this->authorizeProject($project, 'sec_view');
        if (! $this->canFindings($project)) {
            abort(response()->json(['message' => $project->isArchived() ? 'El proyecto está archivado: es de solo lectura.' : 'Revisar hallazgos con IA lo pueden hacer el líder, QA o Seguridad.'], 403));
        }
    }

    private function authorizeProgressRun(Project $project): void
    {
        $this->authorizeProject($project, 'code_view');
        if (! $this->canProgress($project)) {
            abort(response()->json(['message' => $project->isArchived() ? 'El proyecto está archivado: es de solo lectura.' : 'Verificar el avance lo pueden hacer el líder, QA, Seguridad o quien aprueba entregas.'], 403));
        }
    }

    /** @return array{version_id: int|null, sprint_id: int|null} */
    private function progressScope(Request $request, Project $project): array
    {
        $version = $request->input('scope.version_id') ? Version::where('project_id', $project->id)->find((int) $request->input('scope.version_id')) : null;
        $sprint = $request->input('scope.sprint_id') ? Sprint::where('project_id', $project->id)->find((int) $request->input('scope.sprint_id')) : null;
        if (! $version && ! $sprint) {
            $version = Version::where('project_id', $project->id)->where('status', 'en_curso')->orderBy('id')->first();
            if (! $version) {
                abort(response()->json(['message' => 'Elige una versión o un sprint (el proyecto no tiene versión en curso).'], 422));
            }
        }

        return ['version_id' => $sprint ? null : $version?->id, 'sprint_id' => $sprint?->id];
    }

    /** S47 (KIT-04): versiones del kit elegidas (vacío = todas) y otras IA. @return array<string, mixed> */
    private function kitScope(Request $request): array
    {
        $data = $request->validate(['scope.versions' => ['nullable', 'array', 'max:50'], 'scope.versions.*' => ['string', 'max:40']]);
        $versions = array_values(array_unique(array_map('strval', (array) ($data['scope']['versions'] ?? []))));

        return ['versions' => $versions === [] ? null : $versions, 'reviewers' => $this->reviewerIds($request), 'mode' => 'paralelo'];
    }

    /** @return array<string, mixed> */
    private function estimateKit(Project $project, Request $request, KitProgress $kit): array
    {
        $scope = $this->kitScope($request);
        $who = Independence::resolve(Supervisor::provider('supervisor'), Verification::reviewers($scope['reviewers']), Independence::generators($project->id));

        return $kit->estimate($project, $scope, $who['reviewers'], $who['main']) + ['independent' => $who['independent'], 'main' => $who['main_reviewer']?->label()];
    }

    /**
     * D-OIA-1 · Mínimo y máximo de otras IA que fijó el Administrador, en los análisis que permiten elegirlas
     * (código, pantallas, ciberseguridad y avance del kit). El avance de una versión no usa otras IA.
     *
     * @param  list<int>  $ids
     */
    private function assertReviewerCount(Project $project, string $kind, array $ids): void
    {
        if (! in_array($kind, ['completa', 'hallazgos', 'kit'], true)) {
            return;
        }
        $generators = Independence::generators($project->id);
        $available = AiReviewer::orderBy('id')->get()->filter(fn (AiReviewer $r) => $r->ready() && ! Independence::excludes($generators, (string) $r->provider, $r->model))->count();
        app(ReviewerRules::class)->assertCount($ids, $available);
    }

    /** S47 (IAJ-01): una IA del mismo proveedor que la del programador no puede revisar. */
    private function assertIndependent(Project $project, Collection $reviewers): void
    {
        $generators = Independence::generators($project->id);
        if ($bad = $reviewers->first(fn (AiReviewer $r) => Independence::excludes($generators, (string) $r->provider, $r->model))) {
            throw new RuntimeException("«{$bad->name}» no puede revisar: ".Independence::reason((string) $bad->provider, $bad->model));
        }
    }

    /** @return array{severities: list<string>, reviewers: list<int>} */
    private function findingsScope(Request $request): array
    {
        $data = $request->validate(['scope.again' => ['nullable', 'boolean'], 'scope.severities' => ['nullable', 'array', 'max:4'], 'scope.severities.*' => ['string', Rule::in(array_keys(Finding::LEVELS_NAMES))]]);

        return ['severities' => array_values(array_unique((array) ($data['scope']['severities'] ?? ['critica', 'alta']))), 'again' => (bool) ($data['scope']['again'] ?? false), 'reviewers' => $this->reviewerIds($request), 'mode' => $this->mode($request)];
    }

    /** S42-2 · «revision» (la principal busca y las demás confirman) o «paralelo» (todas analizan y se votan). */
    private function mode(Request $request): string
    {
        $request->validate(['scope.mode' => ['nullable', Rule::in(array_keys(CrossReview::MODES))]]);

        return CrossReview::mode($request->input('scope.mode'));
    }

    /** S39-1 · Ids de las IA revisoras elegidas (se comprueban al estimar y al correr). @return list<int> */
    private function reviewerIds(Request $request): array
    {
        $data = $request->validate(['scope.reviewers' => ['nullable', 'array', 'max:'.AiReviewer::MAX_PER_RUN], 'scope.reviewers.*' => ['integer', 'min:1']],
            ['scope.reviewers.max' => 'Elige hasta '.AiReviewer::MAX_PER_RUN.' otras IA por análisis.']);

        return array_values(array_unique(array_map('intval', (array) ($data['scope']['reviewers'] ?? []))));
    }

    /**
     * Opiniones de las IA revisoras y sus votos. Las corridas de S38 guardaban una sola opinión (un objeto): se muestra igual.
     *
     * @return array{opinions: list<array<string, mixed>>, votes: array{confirma: int, rechaza: int, no_se_puede: int}}
     */
    private function opinions(AiVerificationFinding $f): array
    {
        $raw = $f->second_opinion ?? [];
        $list = isset($raw['verdict']) ? [$raw + ['name' => $raw['provider'] ?? 'IA revisora']] : array_values(array_filter($raw, 'is_array'));
        $votes = ['confirma' => 0, 'rechaza' => 0, 'no_se_puede' => 0];
        foreach ($list as $o) {
            if (isset($votes[$o['verdict'] ?? ''])) {
                $votes[$o['verdict']]++;
            }
        }

        return ['opinions' => array_map(fn ($o) => ['name' => $o['name'] ?? null, 'provider' => $o['provider'] ?? null, 'model' => $o['model'] ?? null, 'verdict' => $o['verdict'] ?? null, 'opinion' => $o['opinion'] ?? null, 'evidence' => $o['evidence'] ?? null], $list),
            'votes' => $votes, 'found_by' => array_map(fn ($o) => ['name' => $o['name'] ?? null, 'provider' => $o['provider'] ?? null, 'model' => $o['model'] ?? null], array_values(array_filter((array) ($f->found_by ?? []), 'is_array')))];
    }

    private function asset(Project $project, int $id): SecAsset
    {
        $asset = SecAsset::where('project_id', $project->id)->whereIn('kind', ['repo', 'zip'])->where('active', true)->find($id);
        if (! $asset) {
            abort(response()->json(['message' => 'Elige el repositorio o el ZIP del proyecto que se va a revisar.'], 422));
        }

        return $asset;
    }

    private function finding(Project $project, int $id): AiVerificationFinding
    {
        return AiVerificationFinding::with('verification:id,kind,project_id,scope')->whereHas('verification', fn ($q) => $q->where('project_id', $project->id))->findOrFail($id);
    }

    /** @return array<string, mixed> */
    private function runRow(AiVerification $v): array
    {
        return [
            'id' => $v->id, 'kind' => $v->kind, 'status' => $v->status, 'scope' => array_diff_key((array) $v->scope, ['stories' => true]), 'estimate_tokens' => $v->estimate_tokens, 'estimate_usd' => $v->estimate_usd,
            'parts_total' => $v->parts_total, 'parts_done' => $v->parts_done, 'tokens_used' => $v->tokens_used, 'commit' => $v->commit_sha ? substr($v->commit_sha, 0, 7) : null,
            'summary' => ['verdicts' => $v->summary['verdicts'] ?? [], 'findings' => $v->summary['findings'] ?? [], 'opinions' => $v->summary['opinions'] ?? [], 'consensus' => $v->summary['consensus'] ?? [],
                'part_errors' => $v->summary['part_errors'] ?? [], 'provider' => $v->summary['provider'] ?? null, 'model' => $v->summary['model'] ?? null, 'reviewers' => $v->summary['reviewers'] ?? (isset($v->summary['second']) ? [$v->summary['second'] + ['id' => null, 'name' => 'Segundo revisor']] : []),
                'mode' => $v->summary['mode'] ?? 'revision', 'by_ai' => $v->summary['by_ai'] ?? []],
            'cross' => (bool) ($v->scope['cross'] ?? false),
            // D-TAR: lo gastado hasta ahora y las partes ya enviadas, que se cobran aunque se detenga.
            'spent_usd' => EvalProfiles::realUsd($v), 'sending' => $v->isOpen() || $v->status === 'pausado' ? RunControl::sending($v) : 0,
            // En cuántos PDF sale el resultado (hasta 1000 filas en cada uno).
            'pdf_files' => RunReport::files((int) array_sum((array) ($v->summary['findings'] ?? []))),
            // S47 (IAJ-01, RN-233): si la revisión fue independiente y quién hizo el trabajo principal en vez de la IA del supervisor.
            'independent' => isset($v->scope['independent']) ? (bool) $v->scope['independent'] : null, 'main' => $v->summary['main'] ?? null,
            'evidence' => $v->scope['evidence'] ?? null,
            // S45-2: tanda de una revisión en varias corridas.
            'batch' => is_array($v->scope['batch'] ?? null) ? ['index' => (int) $v->scope['batch']['index'], 'total' => (int) $v->scope['batch']['total'], 'skipped' => (int) ($v->scope['batch']['skipped'] ?? 0)] : null,
            'error' => $v->error, 'by' => $v->requester?->name, 'created_at' => $v->created_at?->toIso8601String(), 'finished_at' => $v->finished_at?->toIso8601String(),
        ];
    }
}

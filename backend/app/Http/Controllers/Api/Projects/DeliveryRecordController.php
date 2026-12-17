<?php

namespace App\Http\Controllers\Api\Projects;

use App\Models\ApiContractCheck;
use App\Models\Delivery;
use App\Models\DeliveryApproval;
use App\Models\DeliveryCommit;
use App\Models\DeliveryControl;
use App\Models\DeliveryTask;
use App\Models\DesignReview;
use App\Models\GateException;
use App\Models\Issue;
use App\Models\Membership;
use App\Models\Project;
use App\Models\ProjectDeliverySetting;
use App\Models\ProjectMember;
use App\Models\QaTestCase;
use App\Models\ScanJob;
use App\Models\SecAsset;
use App\Models\SensitivePath;
use App\Models\TestResult;
use App\Models\TestRun;
use App\Support\Ai\Independence;
use App\Support\Ai\Providers;
use App\Support\Audit\AuditLogger;
use App\Support\Delivery\DeliveryApprovals;
use App\Support\Delivery\DeliveryGate;
use App\Support\Delivery\GateExceptions;
use App\Support\Projects\Activities;
use App\Support\Testing\TestCoverage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

/**
 * S28 · Proyecto › Entregas (ENT-01, ENT-02): expedientes de cada pull request, sus controles y la política
 * (compuerta y nivel de riesgo). Ver: «Ver código y ciclo de vida». Política, «no aplica» y bloquear:
 * «Política de entregas». Validación de seguridad: «Preparar pentest» o «Aceptar riesgos».
 */
class DeliveryRecordController extends ProjectBaseController
{
    public function index(Request $request, Project $project): JsonResponse
    {
        $this->authorizeProject($project, 'code_view');
        $state = $request->query('estado');
        $rows = Delivery::where('project_id', $project->id)
            ->when(is_string($state) && isset(Delivery::STATES[$state]), fn ($q) => $q->where('state', $state))
            ->withCount('tasks')->orderByDesc('updated_at')->limit(200)->get();
        $settings = DeliveryGate::settings($project->id);

        return response()->json(['data' => [
            'deliveries' => $rows->map(fn (Delivery $d) => $this->row($d))->values(),
            'policy' => ['gate_enabled' => $settings->gate_enabled, 'risk_level' => $settings->risk_level],
            'states' => Delivery::STATES,
            'can' => ['policy' => $this->projects->can($request->user(), $project, 'delivery_policy')],
        ]]);
    }

    public function show(Request $request, Project $project, int $delivery): JsonResponse
    {
        $this->authorizeProject($project, 'code_view');
        $model = Delivery::with(['asset:id,name,ref,branch', 'commits', 'tasks.issue:id,number,title,acceptance_criteria'])->where('project_id', $project->id)->findOrFail($delivery);
        $gate = app(DeliveryGate::class)->evaluate($model, refresh: false);
        $user = $request->user();
        $scans = ScanJob::where('asset_id', $model->asset_id)->where('scope', 'rama')
            ->where(fn ($q) => $model->pr_number ? $q->where('pr_number', $model->pr_number) : $q->where('commit_sha', $model->head_sha))
            ->orderByDesc('id')->limit(20)->get(['id', 'commit_sha', 'status', 'summary', 'finished_at', 'queued_at']);

        return response()->json(['data' => $this->row($model->fresh()) + [
            'asset' => $model->asset?->only(['id', 'name', 'ref', 'branch']),
            'controls' => $gate['controls'],
            'commits' => $model->commits->map(fn (DeliveryCommit $c) => ['head_sha' => $c->head_sha, 'tested_sha' => $c->tested_sha, 'source' => $c->source, 'at' => $c->created_at?->toIso8601String(), 'current' => $c->head_sha === $model->head_sha])->values(),
            'tasks' => $model->tasks->map(fn (DeliveryTask $t) => ['key' => $project->key.'-'.$t->issue?->number, 'number' => $t->issue?->number, 'title' => $t->issue?->title, 'linked_by' => $t->linked_by])->values(),
            'scans' => $scans->map(fn (ScanJob $j) => ['id' => $j->id, 'commit' => $j->commit_sha ? substr($j->commit_sha, 0, 7) : null, 'status' => $j->status, 'summary' => $j->summary, 'at' => ($j->finished_at ?? $j->queued_at)?->toIso8601String()])->values(),
            'policy' => DeliveryGate::settings($project->id)->only(['gate_enabled', 'risk_level']),
            'approvals' => DeliveryApproval::with('user:id,name')->where('delivery_id', $model->id)->orderByDesc('id')->get()->map(fn ($a) => ['decision' => $a->decision, 'by' => $a->user?->name, 'commit' => substr($a->head_sha, 0, 7), 'reason' => $a->reason, 'hash' => $a->evidence_hash, 'revoked' => $a->revoked_reason, 'at' => $a->created_at?->toIso8601String()])->values(),
            'exceptions' => GateException::with('owner:id,name')->where('delivery_id', $model->id)->orderByDesc('id')->get()->map(fn ($e) => ['id' => $e->id, 'control' => $e->control, 'reason' => $e->reason, 'owner' => $e->owner?->name, 'risk' => $e->residual_risk, 'expires_on' => $e->expires_on->toDateString(), 'status' => $e->status])->values(),
            'manual_cases' => $this->manualCases($model),
            'design_review' => ($review = DesignReview::with(['creator:id,name', 'decider:id,name'])->where('delivery_id', $model->id)->latest('id')->first()) ? $review->only(['id', 'threats', 'data', 'permissions', 'migration', 'rollback', 'status', 'decision_note']) + ['by' => $review->creator?->name, 'decided_by' => $review->decider?->name, 'mine' => $review->created_by === $user->id] : null,
            'contract' => ($check = ApiContractCheck::where('project_id', $project->id)->where('commit_sha', $model->head_sha)->latest('id')->first()) ? ['breaking' => $check->breaking, 'changes' => array_slice($check->changes, 0, 50)] : null,
            'people' => ProjectMember::with('user:id,name')->where('project_id', $project->id)->withoutPlatformAdmins()->get()->map(fn ($m) => ['id' => $m->user_id, 'name' => $m->user?->name])->values(),
            'can' => [
                'approve' => $this->projects->can($user, $project, 'delivery_approve'),
                'exception' => $this->projects->can($user, $project, 'delivery_exception'),
                'test' => $this->projects->can($user, $project, 'test_manage'),
                'supervisor' => $this->projects->can($user, $project, 'ai_supervisor'),
                'policy' => $this->projects->can($user, $project, 'delivery_policy'),
                'security' => $this->projects->can($user, $project, 'pentest_prep') || $this->projects->can($user, $project, 'sec_accept'),
                'link' => $this->projects->can($user, $project, 'edit_all'),
            ],
        ]]);
    }

    /** S29 (ENT-03): aprobar o rechazar el expediente para su commit vigente (con segundo factor). */
    public function decision(Request $request, Project $project, int $delivery, DeliveryApprovals $approvals): JsonResponse
    {
        $this->authorizeChange($project, 'delivery_approve');
        $model = Delivery::where('project_id', $project->id)->findOrFail($delivery);
        $data = $request->validate(['decision' => ['required', Rule::in(['aprobado', 'rechazado'])], 'reason' => ['nullable', 'string', 'max:2000'], 'code' => ['required', 'string', 'max:20']],
            ['code.required' => 'Escribe el código de tu app autenticadora.']);
        $approval = $approvals->decide($model, $request->user(), $data['decision'], $data['reason'] ?? null, $data['code']);

        return response()->json(['data' => ['id' => $approval->id, 'hash' => $approval->evidence_hash], 'message' => $data['decision'] === 'aprobado'
            ? 'Expediente aprobado para el commit '.substr((string) $model->head_sha, 0, 7).'. Si llega un commit nuevo, la aprobación se anula.'
            : 'Expediente rechazado: vuelve a revisión cuando llegue un commit nuevo.']);
    }

    /** S29 (ENT-03): excepción de un control de esta entrega. */
    public function exception(Request $request, Project $project, int $delivery, GateExceptions $exceptions): JsonResponse
    {
        $this->authorizeChange($project, 'delivery_exception');
        $model = Delivery::where('project_id', $project->id)->findOrFail($delivery);
        $data = $request->validate([
            'control' => ['required', Rule::in(array_keys(DeliveryGate::CONTROLS))],
            'reason' => ['required', 'string', 'min:20', 'max:2000'],
            'owner_id' => ['required', 'integer', 'exists:users,id'],
            'residual_risk' => ['required', Rule::in(array_keys(GateException::RISKS))],
            'days' => ['nullable', 'integer', 'min:1', 'max:'.GateExceptions::MAX_DAYS],
        ], ['reason.min' => 'Explica el motivo en al menos 20 caracteres.', 'days.max' => 'Una excepción dura como máximo '.GateExceptions::MAX_DAYS.' días.']);
        $exception = $exceptions->create($project, $model, null, $data, $request->user());

        return response()->json(['data' => ['id' => $exception->id], 'message' => 'Excepción vigente hasta el '.$exception->expires_on->format('d/m/Y').'. Al vencer, el control vuelve a bloquear y se crea una incidencia para el responsable.'], 201);
    }

    public function revokeException(Request $request, Project $project, int $delivery, int $exception, AuditLogger $audit): JsonResponse
    {
        $this->authorizeChange($project, 'delivery_exception');
        $model = GateException::where('project_id', $project->id)->where('delivery_id', $delivery)->where('status', 'vigente')->findOrFail($exception);
        $model->forceFill(['status' => 'revocada'])->save();
        $audit->record('delivery.exception_revoke', "Quitó la excepción del control «{$model->control}» en {$project->key}", $model);
        if ($d = Delivery::find($delivery)) {
            app(DeliveryGate::class)->evaluate($d, refresh: false);
        }

        return response()->json(['message' => 'Excepción quitada: el control vuelve a evaluarse.']);
    }

    /** S29 (PRU-01): QA registra la ejecución de un caso manual en el commit vigente, con evidencia. */
    public function manualRun(Request $request, Project $project, int $delivery, AuditLogger $audit): JsonResponse
    {
        $this->authorizeChange($project, 'test_manage');
        $model = Delivery::where('project_id', $project->id)->findOrFail($delivery);
        $data = $request->validate([
            'case_id' => ['required', 'integer'],
            'result' => ['required', Rule::in(['pass', 'fail'])],
            'environment' => ['nullable', 'string', 'max:60'],
            'note' => ['nullable', 'string', 'max:2000'],
            'file' => ['nullable', 'file', 'max:10240', 'mimes:pdf,png,jpg,jpeg'],
        ], ['file.max' => 'La evidencia puede pesar hasta 10 MB.', 'file.mimes' => 'La evidencia va en PDF, PNG o JPG.']);
        $case = QaTestCase::where('project_id', $project->id)->where('kind', 'manual')->find((int) $data['case_id']);
        if (! $case || ! $model->head_sha) {
            return response()->json(['message' => $model->head_sha ? 'Ese caso manual no es de este proyecto.' : 'El expediente todavía no tiene un commit.'], 422);
        }
        if ($data['result'] === 'pass' && ! $request->hasFile('file') && trim((string) ($data['note'] ?? '')) === '') {
            return response()->json(['message' => 'Adjunta la evidencia o describe lo que comprobaste.', 'errors' => ['file' => ['Falta la evidencia.']]], 422);
        }
        $run = TestRun::firstOrNew(['project_id' => $project->id, 'delivery_id' => $model->id, 'commit_sha' => $model->head_sha, 'source' => 'manual']);
        $run->fill(['environment' => $data['environment'] ?? $run->environment, 'user_id' => $request->user()->id, 'suite' => 'Manual (QA)']);
        $run->org_id = $project->org_id;
        $run->save();
        $result = new TestResult(['run_id' => $run->id, 'case_id' => $case->id, 'name' => 'manual::'.$case->title, 'status' => $data['result'], 'message' => $data['note'] ?? null]);
        if ($file = $request->file('file')) {
            $content = (string) file_get_contents($file->getRealPath());
            $sha = hash('sha256', $content);
            $path = "pruebas/{$project->org_id}/{$run->id}/{$case->id}-{$sha}.".strtolower($file->extension());
            Storage::disk('local')->put($path, $content);
            $result->forceFill(['evidence_path' => $path, 'evidence_sha256' => $sha]);
        }
        $result->org_id = $project->org_id;
        $result->save();
        $audit->record('tests.manual', "Registró «{$case->title}» como ".($data['result'] === 'pass' ? 'aprobado' : 'fallido')." en el expediente {$model->label()} de {$project->key}", $result, null, ['commit' => $model->head_sha, 'sha256' => $result->evidence_sha256]);
        app(DeliveryGate::class)->evaluate($model, refresh: false);

        return response()->json(['message' => 'Ejecución registrada para el commit '.substr($model->head_sha, 0, 7).'.'], 201);
    }

    /** Vuelve a evaluar los controles automáticos (por ejemplo, después de proteger la rama en GitHub). */
    public function evaluate(Project $project, int $delivery): JsonResponse
    {
        $this->authorizeProject($project, 'code_view');
        $model = Delivery::where('project_id', $project->id)->findOrFail($delivery);
        $gate = app(DeliveryGate::class)->evaluate($model);

        return response()->json(['data' => $gate, 'message' => match ($gate['gate']) {
            'pass' => 'Todos los controles obligatorios pasan.',
            'fail' => 'Hay controles obligatorios que fallan.',
            default => 'Faltan controles obligatorios (sin datos o pendientes): la compuerta sigue cerrada.',
        }]);
    }

    /** Un paso manual (validación de seguridad) o «no aplica» con motivo. */
    public function decide(Request $request, Project $project, int $delivery, string $control, AuditLogger $audit): JsonResponse
    {
        $this->authorizeChange($project, 'code_view');
        $model = Delivery::where('project_id', $project->id)->findOrFail($delivery);
        abort_unless(isset(DeliveryGate::CONTROLS[$control]), 404);
        $data = $request->validate([
            'result' => ['required', Rule::in(['pass', 'fail', 'na'])],
            'reason' => ['nullable', 'string', 'max:1000', Rule::requiredIf(fn () => in_array($request->input('result'), ['na', 'fail'], true))],
        ], ['reason.required' => 'Escribe el motivo.']);
        if (! $model->head_sha) {
            return response()->json(['message' => 'El expediente todavía no tiene un commit.'], 422);
        }
        if (in_array($model->state, Delivery::FINAL, true)) {
            return response()->json(['message' => 'El expediente ya se fusionó: no cambia.'], 422);
        }
        $user = $request->user();
        $allowed = match (true) {
            $data['result'] === 'na' => $this->projects->can($user, $project, 'delivery_policy') && mb_strlen(trim((string) $data['reason'])) >= 10,
            $control === 'validacion_seguridad' => $this->projects->can($user, $project, 'pentest_prep') || $this->projects->can($user, $project, 'sec_accept'),
            $control === 'supervisor_ia' => $this->projects->can($user, $project, 'ai_supervisor') && ! in_array(strtolower((string) Membership::where('user_id', $user->id)->value('github_login')), array_map('strtolower', (array) $model->author_logins), true),
            default => false, // los automáticos no se marcan a mano
        };
        if (! $allowed) {
            return response()->json(['message' => $data['result'] === 'na'
                ? 'Solo quien tiene «Política de entregas» marca un control como «no aplica», con un motivo de al menos 10 caracteres.'
                : 'No puedes marcar este control.'], 403);
        }

        $row = DeliveryControl::firstOrNew(['delivery_id' => $model->id, 'head_sha' => $model->head_sha, 'control' => $control]);
        $row->fill(['result' => $data['result'], 'reason' => $data['reason'] ?? null, 'manual' => true, 'decided_by' => $user->id,
            'detail' => match ($data['result']) {
                'na' => 'No aplica', 'pass' => 'Revisado y aprobado', default => 'Rechazado'
            }]);
        $row->org_id = $model->org_id;
        $row->save();
        $label = DeliveryGate::CONTROLS[$control][0];
        $audit->record('delivery.control', "Marcó «{$label}» como {$data['result']} en el expediente {$model->label()} de {$project->key}", $model, null, ['control' => $control, 'result' => $data['result'], 'reason' => $data['reason'] ?? null, 'commit' => $model->head_sha]);
        $gate = app(DeliveryGate::class)->evaluate($model, refresh: false);

        return response()->json(['data' => $gate, 'message' => 'Control actualizado para el commit '.substr($model->head_sha, 0, 7).'.']);
    }

    public function link(Request $request, Project $project, int $delivery): JsonResponse
    {
        $this->authorizeChange($project, 'edit_all');
        $model = Delivery::where('project_id', $project->id)->findOrFail($delivery);
        $number = (int) $request->validate(['number' => ['required', 'integer', 'min:1']])['number'];
        $issue = Issue::where('project_id', $project->id)->where('number', $number)->first();
        if (! $issue) {
            return response()->json(['message' => "No existe {$project->key}-{$number} en el proyecto.", 'errors' => ['number' => ['No existe en el proyecto.']]], 422);
        }
        $task = DeliveryTask::firstOrNew(['delivery_id' => $model->id, 'issue_id' => $issue->id]);
        $task->fill(['linked_by' => $task->exists ? $task->linked_by : 'manual', 'user_id' => $request->user()->id]);
        $task->org_id = $model->org_id;
        $task->save();
        Activities::log($project, null, 'delivery.link', "Vinculó {$project->key}-{$number} al expediente {$model->label()}");

        return response()->json(['message' => "{$project->key}-{$number} vinculada al expediente."]);
    }

    public function block(Request $request, Project $project, int $delivery, AuditLogger $audit): JsonResponse
    {
        $this->authorizeChange($project, 'delivery_policy');
        $model = Delivery::where('project_id', $project->id)->findOrFail($delivery);
        $data = $request->validate(['blocked' => ['required', 'boolean'], 'reason' => ['nullable', 'string', 'max:500', 'required_if:blocked,true']], ['reason.required_if' => 'Escribe por qué se detiene.']);
        if (in_array($model->state, Delivery::FINAL, true)) {
            return response()->json(['message' => 'El expediente ya se fusionó.'], 422);
        }
        if ($data['blocked']) {
            $model->forceFill(['state_before_block' => $model->state === 'bloqueado' ? $model->state_before_block : $model->state, 'state' => 'bloqueado', 'block_reason' => $data['reason']])->save();
        } else {
            $model->forceFill(['state' => $model->state_before_block ?: 'revision_automatica', 'state_before_block' => null, 'block_reason' => null])->save();
            app(DeliveryGate::class)->evaluate($model, refresh: false);
        }
        $audit->record('delivery.block', ($data['blocked'] ? 'Detuvo' : 'Reanudó')." el expediente {$model->label()} de {$project->key}", $model, null, ['reason' => $data['reason'] ?? null]);

        return response()->json(['message' => $data['blocked'] ? 'Expediente detenido.' : 'Expediente reanudado.']);
    }

    public function policy(Request $request, Project $project): JsonResponse
    {
        $this->authorizeProject($project, 'code_view');
        $settings = DeliveryGate::settings($project->id);
        if (! $settings->exists) {
            $settings->risk_level = $this->suggestedLevel($project);
        }

        return response()->json(['data' => [
            'gate_enabled' => $settings->gate_enabled,
            'risk_level' => $settings->risk_level,
            'generator_ai' => $settings->generator_ai,
            // S47 (IAJ-01): proveedores con los que programa el equipo y lo que no se reconoció del texto de antes.
            'generator_providers' => Independence::normalize((array) ($settings->generator_providers ?? [])),
            'generator_note' => $settings->generator_note,
            'providers' => collect(Providers::LIST)->except('compatible')->map(fn ($p, $key) => ['key' => $key, 'label' => $p['label']])->values(),
            'sensitive_paths' => SensitivePath::where('project_id', $project->id)->orderBy('path_glob')->get(['id', 'path_glob', 'reason'])->values(),
            'levels' => ProjectDeliverySetting::LEVELS,
            'controls' => collect(DeliveryGate::CONTROLS)->map(fn ($c, $key) => ['control' => $key, 'label' => $c[0], 'automatic' => $c[1], 'levels' => array_values(array_filter(array_keys(ProjectDeliverySetting::LEVELS), fn ($l) => in_array($key, DeliveryGate::required($l), true)))])->values(),
            'can' => ['policy' => $this->projects->can($request->user(), $project, 'delivery_policy')],
        ]]);
    }

    /** S34b (ARQ-01): rutas sensibles del proyecto (reemplaza la lista completa). */
    public function sensitivePaths(Request $request, Project $project, AuditLogger $audit): JsonResponse
    {
        $this->authorizeChange($project, 'delivery_policy');
        $data = $request->validate(['paths' => ['present', 'array', 'max:50'], 'paths.*.path_glob' => ['required', 'string', 'max:255', 'regex:/^[^\s]+$/'], 'paths.*.reason' => ['required', 'string', 'min:3', 'max:255']]);
        DB::transaction(function () use ($project, $data, $request): void {
            SensitivePath::where('project_id', $project->id)->delete();
            foreach ($data['paths'] as $p) {
                SensitivePath::create(['project_id' => $project->id, 'path_glob' => ltrim($p['path_glob'], '/'), 'reason' => $p['reason'], 'created_by' => $request->user()->id]);
            }
        });
        $audit->record('delivery.sensitive_paths', "Cambió las rutas sensibles de {$project->key} (".count($data['paths']).')', $project, null, ['rutas' => array_column($data['paths'], 'path_glob')]);

        return response()->json(['message' => 'Rutas sensibles guardadas: los PR que las toquen piden revisión de diseño.']);
    }

    /** S34b (ARQ-01): el equipo del PR registra la revisión de diseño (una versión nueva vuelve a «pendiente»). */
    public function designReview(Request $request, Project $project, int $delivery): JsonResponse
    {
        $this->authorizeChange($project, 'code_view');
        $model = Delivery::where('project_id', $project->id)->findOrFail($delivery);
        $data = $request->validate(['threats' => ['required', 'string', 'min:10', 'max:4000'], 'data' => ['required', 'string', 'min:3', 'max:4000'], 'permissions' => ['required', 'string', 'min:3', 'max:4000'], 'migration' => ['required', 'string', 'min:3', 'max:4000'], 'rollback' => ['required', 'string', 'min:10', 'max:4000']]);
        DesignReview::create($data + ['delivery_id' => $model->id, 'status' => 'pendiente', 'created_by' => $request->user()->id]);
        Activities::log($project, null, 'delivery.design_review', 'Registró la revisión de diseño del expediente '.$model->label());
        app(DeliveryGate::class)->evaluate($model, refresh: false);

        return response()->json(['message' => 'Revisión de diseño registrada: espera que la apruebe otra persona.'], 201);
    }

    /** La aprueba o rechaza quien aprueba entregas, y nunca quien la escribió. */
    public function decideDesignReview(Request $request, Project $project, int $delivery, AuditLogger $audit): JsonResponse
    {
        $this->authorizeChange($project, 'delivery_approve');
        $model = Delivery::where('project_id', $project->id)->findOrFail($delivery);
        $data = $request->validate(['decision' => ['required', Rule::in(['aprobada', 'rechazada'])], 'note' => ['nullable', 'string', 'max:500', 'required_if:decision,rechazada']]);
        $review = DesignReview::where('delivery_id', $model->id)->latest('id')->first();
        $stale = $review?->status === 'aprobada' && $review->head_sha !== $model->head_sha;
        if (! $review || ($review->status !== 'pendiente' && ! $stale)) {
            return response()->json(['message' => 'No hay una revisión de diseño pendiente.'], 404);
        }
        if ($review->created_by === $request->user()->id) {
            return response()->json(['message' => 'Quien escribió la revisión de diseño no puede aprobarla.'], 422);
        }
        $review->forceFill(['status' => $data['decision'], 'decision_note' => $data['note'] ?? null, 'decided_by' => $request->user()->id, 'decided_at' => now(), 'head_sha' => $model->head_sha])->save();
        $audit->record('delivery.design_review_decided', 'Revisión de diseño '.$data['decision'].' en el expediente '.$model->label(), $model, null, ['nota' => $data['note'] ?? null]);
        app(DeliveryGate::class)->evaluate($model, refresh: false);

        return response()->json(['message' => $data['decision'] === 'aprobada' ? 'Revisión de diseño aprobada.' : 'Revisión de diseño rechazada.']);
    }

    public function updatePolicy(Request $request, Project $project, AuditLogger $audit): JsonResponse
    {
        $this->authorizeChange($project, 'delivery_policy');
        $data = $request->validate([
            'gate_enabled' => ['required', 'boolean'], 'risk_level' => ['required', Rule::in(array_keys(ProjectDeliverySetting::LEVELS))],
            'generator_providers' => ['sometimes', 'array', 'max:11'], 'generator_providers.*' => ['string', Rule::in(array_keys(Providers::LIST))],
            'generator_ai' => ['sometimes', 'nullable', 'string', 'max:120'],
        ]);
        // Compatibilidad (S30): el texto libre de antes se convierte a proveedores.
        if (! array_key_exists('generator_providers', $data) && array_key_exists('generator_ai', $data)) {
            $parsed = Independence::fromText($data['generator_ai']);
            $data['generator_providers'] = $parsed['providers'];
            $data['generator_note_text'] = $parsed['unknown'] !== '' ? $data['generator_ai'] : null;
        }
        $settings = DeliveryGate::settings($project->id);
        $before = $settings->exists ? $settings->only(['gate_enabled', 'risk_level', 'generator_providers']) : null;
        if (array_key_exists('generator_providers', $data)) {
            // S47 (IAJ-01): al elegir con las casillas, el texto de antes ya no se usa.
            $data['generator_providers'] = Independence::normalize($data['generator_providers']);
            $data['generator_note'] = isset($data['generator_note_text']) ? mb_substr((string) $data['generator_note_text'], 0, 120) : null;
            unset($data['generator_note_text']);
        }
        $settings->fill($data + ['updated_by' => $request->user()->id]);
        $settings->org_id = $project->org_id;
        $settings->save();
        $audit->record('delivery.policy', "Cambió la política de entregas de {$project->key}: compuerta ".($data['gate_enabled'] ? 'encendida' : 'apagada').", nivel {$data['risk_level']}", $project, $before, $settings->only(['gate_enabled', 'risk_level', 'generator_providers']));

        return response()->json(['message' => $data['gate_enabled'] ? 'Compuerta encendida: los controles obligatorios del nivel '.ProjectDeliverySetting::LEVELS[$data['risk_level']].' bloquean cada entrega hasta pasar.' : 'Compuerta apagada: los expedientes se siguen registrando, pero no bloquean.']);
    }

    /** @return list<array<string, mixed>> casos manuales de las incidencias vinculadas, con su última ejecución en el commit vigente */
    private function manualCases(Delivery $delivery): array
    {
        $issueIds = DeliveryTask::where('delivery_id', $delivery->id)->pluck('issue_id');
        $latest = app(TestCoverage::class)->latestManual($delivery);

        return QaTestCase::where('project_id', $delivery->project_id)->where('kind', 'manual')->whereIn('issue_id', $issueIds->all() ?: [0])->orderBy('id')->get()
            ->map(fn (QaTestCase $c) => ['id' => $c->id, 'title' => $c->title, 'status' => $c->status, 'steps' => $c->steps, 'expected' => $c->expected, 'last' => isset($latest[$c->id]) ? ['result' => $latest[$c->id]->status, 'note' => $latest[$c->id]->message, 'evidence' => $latest[$c->id]->evidence_path !== null] : null])->values()->all();
    }

    /** El nivel sugerido sale de la criticidad del activo principal (el primer repositorio). */
    private function suggestedLevel(Project $project): string
    {
        $criticality = $project->id ? SecAsset::where('project_id', $project->id)->where('kind', 'repo')->orderBy('id')->value('criticality') : null;

        return match ($criticality) {
            'critica' => 'critico', 'alta' => 'alto', 'baja' => 'bajo', default => 'medio',
        };
    }

    /** @return array<string, mixed> */
    private function row(Delivery $d): array
    {
        return [
            'id' => $d->id,
            'label' => $d->label(),
            'pr' => $d->pr_number,
            'title' => $d->title,
            'source_branch' => $d->source_branch,
            'target_branch' => $d->target_branch,
            'head' => $d->head_sha ? substr($d->head_sha, 0, 7) : null,
            'head_sha' => $d->head_sha,
            'tested_sha' => $d->tested_sha,
            'authors' => $d->author_logins ?? [],
            'state' => $d->state,
            'state_label' => Delivery::STATES[$d->state] ?? $d->state,
            'gate' => $d->gate,
            'block_reason' => $d->block_reason,
            'merged_without_approval' => $d->merged_without_approval,
            'merged_at' => $d->merged_at?->toIso8601String(),
            'tasks_count' => $d->tasks_count ?? null,
            'updated_at' => $d->updated_at?->toIso8601String(),
        ];
    }
}

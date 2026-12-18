<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AiVerification;
use App\Models\OrgRule;
use App\Models\ScanJob;
use App\Models\ScanRunner;
use App\Models\SecAsset;
use App\Models\ZapAuthProfile;
use App\Support\Ai\Verification;
use App\Support\Defects\Defects;
use App\Support\Kits\KitProgress;
use App\Support\Network\PublicAddress;
use App\Support\Security\DomainVerifier;
use App\Support\Security\IntelSync;
use App\Support\Security\ResultParser;
use App\Support\Security\ScanIngest;
use App\Support\Security\Scanning;
use App\Support\Tenancy\OrgContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

/**
 * API de los runners (paso 2 de S4). El runner no toca la base de datos: pide trabajos, descarga lo que
 * necesita, envía su bitácora y los resultados. Se autentica con su token («Bearer tfr_…»); un runner
 * solo puede tocar los trabajos que tomó él.
 */
class RunnerApiController extends Controller
{
    public function __construct(private readonly OrgContext $context) {}

    public function config(Request $request): JsonResponse
    {
        $this->runner($request);
        $state = IntelSync::state();

        return response()->json(['data' => ['offline' => $state['offline'], 'trivy_db' => $state['enabled']['trivy'] && ! $state['offline'], 'osv' => $state['enabled']['osv'] && ! $state['offline']]]);
    }

    /** Reglas propias de Opengrep (se descargan en cada trabajo: se actualizan sin reconstruir el runner). */
    public function rules(Request $request): Response
    {
        $runner = $this->runner($request);

        // S34b (LEC-02): ?conjunto=propias&trabajo=ID: las reglas activas de la organización de ESE trabajo (nunca de otra).
        if ($request->query('conjunto') === 'propias') {
            $job = $this->ownJob($request, (int) $request->query('trabajo'));
            $yaml = $this->context->runForOrg($job->org_id, fn () => Defects::activeRulesYaml());

            return response($yaml, 200, ['Content-Type' => 'text/yaml; charset=UTF-8']);
        }

        // ?conjunto=datos: reglas de datos personales (S13-4), que se corren aparte.
        $file = $request->query('conjunto') === 'datos' ? 'taskflow-datos.yml' : 'taskflow-owasp.yml';

        return response(file_get_contents(resource_path('security/'.$file)), 200, ['Content-Type' => 'text/yaml; charset=UTF-8']);
    }

    /**
     * S34b (RN-211): el runner de código toma una regla propia que espera su prueba (la más antigua de las organizaciones
     * que puede atender) y recibe sus casos positivos y negativos.
     */
    public function claimRuleTest(Request $request): JsonResponse|Response
    {
        $runner = $this->runner($request);
        if ($runner->kind !== 'codigo') {
            return response()->noContent();
        }
        $rule = $this->context->runAsSystem(fn () => OrgRule::where('test_status', 'en_prueba')->when($runner->org_id, fn ($q) => $q->where('org_id', $runner->org_id))->orderBy('updated_at')->first());
        if (! $rule) {
            return response()->noContent();
        }

        return response()->json(['data' => ['id' => $rule->id, 'body' => $rule->body, 'language' => $rule->language, 'extension' => Defects::LANGUAGES[$rule->language] ?? 'txt', 'positive' => $rule->positive_cases, 'negative' => $rule->negative_cases]]);
    }

    public function ruleTestResult(Request $request, int $rule, Defects $defects): JsonResponse
    {
        $runner = $this->runner($request);
        $data = $request->validate(['positive_hits' => ['present', 'array'], 'positive_hits.*' => ['integer', 'min:1'], 'negative_hits' => ['present', 'array'], 'negative_hits.*' => ['integer', 'min:1'], 'error' => ['nullable', 'string', 'max:1000']]);
        $model = $this->context->runAsSystem(fn () => OrgRule::where('test_status', 'en_prueba')->when($runner->org_id, fn ($q) => $q->where('org_id', $runner->org_id))->find($rule));
        if (! $model) {
            return response()->json(['message' => 'Esa regla no espera prueba.'], 404);
        }
        $this->context->runForOrg($model->org_id, fn () => $defects->recordTest($model, $data['positive_hits'], $data['negative_hits'], $data['error'] ?? null));

        return response()->json(['message' => 'Prueba registrada.']);
    }

    /**
     * S35 (SEC-21): el runner DAST toma un perfil de acceso que espera su prueba de inicio de sesión. Las credenciales
     * viajan solo en esta respuesta (nunca se escriben en la bitácora).
     */
    public function claimLoginTest(Request $request): JsonResponse|Response
    {
        $runner = $this->runner($request);
        if ($runner->kind !== 'dast') {
            return response()->noContent();
        }
        $p = $this->context->runAsSystem(fn () => ZapAuthProfile::with('asset')->where('test_status', 'en_prueba')->when($runner->org_id, fn ($q) => $q->where('org_id', $runner->org_id))->orderBy('updated_at')->first());
        if (! $p || ! $p->asset) {
            return response()->noContent();
        }
        $problem = match (true) {
            ! $p->asset->letterOk() => 'falta la carta de autorización vigente',
            ($d = DomainVerifier::problem($p->asset)) !== null => $d,
            ($i = PublicAddress::scanTargetProblem($p->asset->ref)) !== null => $i,
            default => null,
        };
        if ($problem !== null) {
            $this->context->runAsSystem(fn () => $p->forceFill(['test_status' => 'falla', 'test_detail' => 'No se probó: '.$problem, 'tested_at' => now()])->save());

            return response()->noContent();
        }

        return response()->json(['data' => ['id' => $p->id, 'url' => rtrim($p->asset->ref, '/'), 'method' => $p->method, 'login_url' => $p->login_url, 'login_body' => $p->login_body, 'logged_in_regex' => $p->logged_in_regex, 'logged_out_regex' => $p->logged_out_regex, 'check_path' => $p->check_path, 'users' => $p->users()]]);
    }

    public function loginTestResult(Request $request, int $profile): JsonResponse
    {
        $runner = $this->runner($request);
        $data = $request->validate(['results' => ['required', 'array', 'max:3'], 'results.*.role' => ['required', 'string', 'max:60'], 'results.*.ok' => ['required', 'boolean'], 'results.*.detail' => ['nullable', 'string', 'max:300']]);
        $p = $this->context->runAsSystem(fn () => ZapAuthProfile::where('test_status', 'en_prueba')->when($runner->org_id, fn ($q) => $q->where('org_id', $runner->org_id))->find($profile));
        if (! $p) {
            return response()->json(['message' => 'Ese perfil no espera prueba.'], 404);
        }
        $ok = collect($data['results'])->every(fn ($r) => $r['ok']);
        $detail = collect($data['results'])->map(fn ($r) => $r['role'].': '.($r['ok'] ? 'inicia sesión' : 'no inicia sesión').(empty($r['detail']) ? '' : ' ('.$r['detail'].')'))->implode(' · ');
        $this->context->runAsSystem(fn () => $p->forceFill(['test_status' => $ok ? 'ok' : 'falla', 'test_detail' => mb_substr($detail, 0, 1000), 'tested_at' => now()])->save());

        return response()->json(['message' => 'Prueba registrada.']);
    }

    /** Toma el siguiente trabajo (204 si no hay). */
    public function claim(Request $request, Scanning $scanning): JsonResponse|Response
    {
        $runner = $this->runner($request);
        $job = $scanning->claim($runner);

        return $job ? response()->json(['data' => $job]) : response()->noContent();
    }

    /** Archivo ZIP del activo (solo para el trabajo que el runner tiene tomado). */
    public function download(Request $request, int $job): Response
    {
        $model = $this->ownJob($request, $job);
        $asset = $this->context->runForOrg($model->org_id, fn () => $model->asset()->first());
        if (! $asset || ! in_array($asset->kind, SecAsset::WITH_FILE, true) || ! $asset->file_path) {
            return response()->json(['message' => 'Este trabajo no tiene archivo.'], 404);
        }
        $ext = pathinfo((string) $asset->file_path, PATHINFO_EXTENSION) ?: 'bin';

        return Storage::disk('local')->download($asset->file_path, "activo-{$asset->id}.{$ext}", ['Content-Type' => 'application/octet-stream']);
    }

    public function log(Request $request, int $job): JsonResponse
    {
        $model = $this->ownJob($request, $job);
        $data = $request->validate(['lines' => ['required', 'array', 'max:50'], 'lines.*' => ['string', 'max:500']]);
        $this->context->runForOrg($model->org_id, function () use ($model, $data): void {
            foreach ($data['lines'] as $line) {
                // D-SSH-5: la consola nunca guarda claves, aunque el runner se descuide.
                $model->appendLog(Str::limit(ResultParser::redactText(preg_replace('/[\x00-\x1F]/', ' ', $line) ?? ''), 480));
            }
            $model->save();
        });

        return response()->json(['message' => 'Anotado.']);
    }

    /** Fin del trabajo: los archivos de resultados (si hay) y el estado. */
    public function finish(Request $request, int $job, ScanIngest $ingest): JsonResponse
    {
        $model = $this->ownJob($request, $job);
        $v = Validator::make($request->all(), [
            'status' => ['required', 'in:ok,fallo'],
            'error' => ['nullable', 'string', 'max:400'],
            'commit' => ['nullable', 'string', 'regex:/^[0-9a-fA-F]{7,40}$/'],
            'files' => ['nullable', 'array', 'max:'.ScanIngest::MAX_FILES],
            'files.*' => ['file', 'max:'.(ScanIngest::MAX_BYTES / 1024)],
        ]);
        if ($v->fails()) {
            return response()->json(['message' => $v->errors()->first(), 'errors' => $v->errors()], 422);
        }

        return $this->context->runForOrg($model->org_id, function () use ($request, $model, $ingest): JsonResponse {
            if ($request->input('commit')) {
                $model->commit_sha = strtolower($request->input('commit'));
            }
            $files = $request->file('files') ?? [];
            if ($request->input('status') === 'fallo' && $files === []) {
                $model->appendLog('Falló: '.($request->input('error') ?: 'sin detalle'));
                $model->forceFill(['status' => 'fallo', 'error' => Str::limit((string) ($request->input('error') ?: 'El runner no pudo terminar.'), 490), 'finished_at' => now()])->save();
                if (array_intersect(['revision_ia', 'kit_ia'], $model->engines ?? []) !== []) {
                    app(Verification::class)->failForJob($model, 'El runner falló: '.Str::limit((string) ($request->input('error') ?: 'sin detalle'), 300));
                }

                return response()->json(['message' => 'Registrado como fallido.']);
            }
            if ($request->input('error')) {
                $model->appendLog('Aviso del runner: '.$request->input('error'));
            }
            $model->save();
            $ingest->store($model, $files);

            return response()->json(['message' => 'Resultados recibidos.'], 202);
        });
    }

    /** S37 (A): una parte de la revisión completa con IA. Responde si hay que detenerse. */
    public function reviewPart(Request $request, int $job, Verification $verification): JsonResponse
    {
        $model = $this->ownReviewJob($request, $job);
        $data = Validator::make($request->all(), [
            'index' => ['required', 'integer', 'min:1', 'max:'.Verification::MAX_WHOLE_PARTS],
            'total' => ['required', 'integer', 'min:1', 'max:'.Verification::MAX_WHOLE_PARTS],
            'files' => ['required', 'array', 'min:1', 'max:'.Verification::MAX_FILES_PER_PART],
            'files.*.path' => ['required', 'string', 'max:500'],
            'files.*.content' => ['present', 'nullable', 'string', 'max:'.Verification::MAX_FILE_BYTES],
            // D-GRA-5 (runner 1.6.0): huella de git del archivo y, si va partido, qué trozo es.
            'files.*.sha' => ['nullable', 'string', 'regex:/^[0-9a-f]{40}$/'],
            'files.*.piece' => ['nullable', 'integer', 'min:1', 'max:10000'],
            'files.*.pieces' => ['nullable', 'integer', 'min:1', 'max:10000'],
        ]);
        if ($data->fails()) {
            return response()->json(['message' => $data->errors()->first()], 422);
        }

        return $this->context->runForOrg($model->org_id, function () use ($request, $model, $verification): JsonResponse {
            $run = AiVerification::where('scan_job_id', $model->id)->first();
            if (! $run || $run->status === 'cancelado' || $model->stop_requested_at) {
                return response()->json(['data' => ['stop' => true]]);
            }
            try {
                $new = $verification->receivePart($run, (int) $request->input('index'), (int) $request->input('total'), array_map(fn ($f) => ['path' => (string) $f['path'], 'content' => (string) ($f['content'] ?? ''), 'sha' => $f['sha'] ?? null, 'piece' => $f['piece'] ?? 1, 'pieces' => $f['pieces'] ?? 1], (array) $request->input('files')));
            } catch (RuntimeException $e) {
                $run->forceFill(['status' => 'fallo', 'error' => Str::limit($e->getMessage(), 490), 'finished_at' => now()])->save();
                $model->forceFill(['stop_requested_at' => now()])->save();

                return response()->json(['data' => ['stop' => true], 'message' => $e->getMessage()], 422);
            }
            if (! $new) {
                return response()->json(['data' => ['stop' => false, 'duplicate' => true], 'message' => 'Esa parte ya se había recibido: no se revisa ni se cobra dos veces.']);
            }
            $model->appendLog('Parte '.$request->input('index').' de '.$request->input('total').' entregada para la revisión con IA.');
            $model->save();

            return response()->json(['data' => ['stop' => false]]);
        });
    }

    /** S37 (A): el runner terminó de entregar las partes. */
    public function reviewDone(Request $request, int $job, Verification $verification): JsonResponse
    {
        $model = $this->ownReviewJob($request, $job);
        $data = $request->validate(['parts' => ['required', 'integer', 'min:0', 'max:'.Verification::MAX_WHOLE_PARTS], 'commit' => ['nullable', 'string', 'regex:/^[0-9a-fA-F]{7,40}$/']]);

        return $this->context->runForOrg($model->org_id, function () use ($model, $data, $verification): JsonResponse {
            $model->appendLog("Revisión con IA: {$data['parts']} partes entregadas; la IA las revisa en segundo plano.");
            $model->forceFill(['status' => 'terminado', 'commit_sha' => isset($data['commit']) ? strtolower($data['commit']) : null, 'finished_at' => now()])->save();
            if (($run = AiVerification::where('scan_job_id', $model->id)->first()) && $run->isOpen()) {
                $verification->runnerFinished($run, isset($data['commit']) ? strtolower($data['commit']) : null, (int) $data['parts']);
            }

            return response()->json(['message' => 'Recibido.']);
        });
    }

    /** S47 (KIT-04): el runner entrega la evidencia de algunas historias del kit. Responde si hay que detenerse. */
    public function kitEvidence(Request $request, int $job, KitProgress $kit): JsonResponse
    {
        $model = $this->ownKitJob($request, $job);
        $data = Validator::make($request->all(), [
            'stories' => ['required', 'array', 'min:1', 'max:'.KitProgress::STORIES_PER_POST],
            'stories.*.item_id' => ['required', 'integer'],
            'stories.*.files' => ['present', 'array', 'max:'.KitProgress::MAX_FILES],
            'stories.*.files.*.path' => ['required', 'string', 'max:500'],
            'stories.*.files.*.content' => ['present', 'nullable', 'string', 'max:'.KitProgress::MAX_CHARS],
            'stories.*.files.*.source' => ['required', Rule::in(['codigo', 'palabras'])],
        ]);
        if ($data->fails()) {
            return response()->json(['message' => $data->errors()->first()], 422);
        }

        return $this->context->runForOrg($model->org_id, function () use ($request, $model, $kit): JsonResponse {
            $run = AiVerification::where('scan_job_id', $model->id)->first();
            if (! $run || $run->status !== 'corriendo' || $model->stop_requested_at) {
                return response()->json(['data' => ['stop' => true]]);
            }
            $stories = array_map(fn ($s) => ['item_id' => (int) $s['item_id'], 'files' => array_map(fn ($f) => ['path' => (string) $f['path'], 'content' => (string) ($f['content'] ?? ''), 'source' => (string) $f['source']], (array) $s['files'])], (array) $request->input('stories'));
            $queued = $kit->receiveEvidence($run, $stories);
            $model->appendLog('Evidencia de '.count($stories)." historias entregada ({$queued} van a la IA).");
            $model->save();

            return response()->json(['data' => ['stop' => false]]);
        });
    }

    /** S47 (KIT-04): el runner terminó de buscar la evidencia. */
    public function kitDone(Request $request, int $job, KitProgress $kit): JsonResponse
    {
        $model = $this->ownKitJob($request, $job);
        $data = $request->validate(['commit' => ['nullable', 'string', 'regex:/^[0-9a-fA-F]{7,40}$/']]);

        return $this->context->runForOrg($model->org_id, function () use ($model, $data, $kit): JsonResponse {
            $model->appendLog('Avance del kit: evidencia entregada; la IA revisa las historias en segundo plano.');
            $model->forceFill(['status' => 'terminado', 'commit_sha' => isset($data['commit']) ? strtolower($data['commit']) : null, 'finished_at' => now()])->save();
            if (($run = AiVerification::where('scan_job_id', $model->id)->first()) && $run->isOpen()) {
                $kit->runnerFinished($run, isset($data['commit']) ? strtolower($data['commit']) : null);
            }

            return response()->json(['message' => 'Recibido.']);
        });
    }

    /**
     * S31 (PEN-02): el runner pregunta cada 30 s durante un escaneo dinámico si debe seguir. Si alguien pulsó
     * «Detener ahora», responde stop y el runner corta ZAP y cierra el trabajo como cancelado.
     */
    public function ping(Request $request, int $job): JsonResponse
    {
        $model = $this->ownJob($request, $job);
        $stop = $model->stop_requested_at !== null || $model->status === 'cancelado';
        if ($stop && $model->status === 'corriendo') {
            $this->context->runForOrg($model->org_id, function () use ($model): void {
                $model->appendLog('Detenido a pedido: el runner corta el escaneo.');
                $model->forceFill(['status' => 'cancelado', 'error' => 'Detenido a pedido («Detener ahora»).', 'finished_at' => now()])->save();
            });
        }

        return response()->json(['data' => ['stop' => $stop]]);
    }

    /** Valida el token del runner y anota su último contacto. */
    private function runner(Request $request): ScanRunner
    {
        $plain = (string) $request->bearerToken();
        $runner = str_starts_with($plain, 'tfr_') ? $this->context->runAsSystem(fn () => ScanRunner::where('token_hash', hash('sha256', $plain))->first()) : null;
        if (! $runner || ! $runner->isActive()) {
            abort(response()->json(['message' => 'Token de runner no válido o revocado.'], 401));
        }
        $this->context->runAsSystem(fn () => $runner->forceFill(['last_seen_at' => now(), 'last_ip' => $request->ip(), 'version' => Str::limit((string) $request->header('X-Runner-Version', ''), 20, '') ?: $runner->version])->save());

        return $runner;
    }

    /** S37: solo un trabajo de revisión con IA acepta partes y su aviso de fin (un escaneo normal no se cierra así). */
    private function ownReviewJob(Request $request, int $job): ScanJob
    {
        $model = $this->ownJob($request, $job);
        if (! in_array('revision_ia', $model->engines ?? [], true)) {
            abort(response()->json(['message' => 'Ese trabajo no es una revisión con IA.'], 404));
        }

        return $model;
    }

    /** S47: solo un trabajo del avance del kit acepta evidencia. */
    private function ownKitJob(Request $request, int $job): ScanJob
    {
        $model = $this->ownJob($request, $job);
        if (! in_array('kit_ia', $model->engines ?? [], true)) {
            abort(response()->json(['message' => 'Ese trabajo no es un avance del kit.'], 404));
        }

        return $model;
    }

    private function ownJob(Request $request, int $job): ScanJob
    {
        $runner = $this->runner($request);
        $model = $this->context->runAsSystem(fn () => ScanJob::find($job));
        if (! $model || $model->runner_id !== $runner->id || $model->status !== 'corriendo') {
            abort(response()->json(['message' => 'Ese trabajo no es de este runner o ya terminó.'], 404));
        }

        return $model;
    }
}

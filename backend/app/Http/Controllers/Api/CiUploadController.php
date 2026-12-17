<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ApiContractCheck;
use App\Models\CiToken;
use App\Models\Delivery;
use App\Models\Organization;
use App\Models\Project;
use App\Models\ScanJob;
use App\Models\SecAsset;
use App\Support\Delivery\Deliveries;
use App\Support\Delivery\DeliveryGate;
use App\Support\Security\ScanIngest;
use App\Support\Tenancy\OrgContext;
use App\Support\Testing\TestResults;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\HttpFoundation\Response;

/**
 * El CI envía aquí los resultados de sus escáneres (paso 1 de S4). Se autentica con el token de CI del
 * proyecto («Authorization: Bearer tfc_…»), que solo sirve para esto. El código nunca sale del CI:
 * solo llegan los archivos de resultados. Se responde enseguida y los archivos se procesan después.
 */
class CiUploadController extends Controller
{
    /** Reglas propias de Opengrep para que el CI escanee con las mismas reglas que el runner. */
    public function rules(Request $request, OrgContext $context): Response
    {
        if (! $this->token($request, $context)) {
            return response()->json(['message' => 'Token de CI no válido, vencido o revocado.'], 401);
        }

        return response(file_get_contents(resource_path('security/taskflow-owasp.yml')), 200, ['Content-Type' => 'text/yaml; charset=UTF-8']);
    }

    public function __invoke(Request $request, OrgContext $context, ScanIngest $ingest): JsonResponse
    {
        $token = $this->token($request, $context);
        if (! $token) {
            return response()->json(['message' => 'Token de CI no válido, vencido o revocado.'], 401);
        }

        return $context->runForOrg($token->org_id, function () use ($request, $token, $ingest, $context): JsonResponse {
            $project = Project::find($token->project_id);
            if (! $project || $project->isArchived()) {
                return response()->json(['message' => 'El proyecto no recibe resultados (archivado o en la papelera).'], 403);
            }
            // S14: una cuenta en solo lectura no recibe resultados nuevos.
            if ($context->runAsSystem(fn () => Organization::find($token->org_id))?->isReadOnly()) {
                return response()->json(['message' => 'La cuenta de la organización está en solo lectura: no recibe resultados hasta regularizar el pago.'], 423);
            }
            // Si el CI dice a qué proyecto envía, debe coincidir con el del token.
            if ($request->filled('project') && strtoupper((string) $request->input('project')) !== $project->key) {
                return response()->json(['message' => 'Este token es de otro proyecto.'], 403);
            }

            $v = Validator::make($request->all(), [
                'asset' => ['nullable', 'string', 'max:500'],
                'commit' => ['nullable', 'string', 'regex:/^[0-9a-fA-F]{7,40}$/'],
                'branch' => ['nullable', 'string', 'max:120'],
                // S25 (SEC-17): número del pull request y rama de origen (vacíos en un push).
                'pr' => ['nullable', 'integer', 'min:1', 'max:2000000000'],
                'source_branch' => ['nullable', 'string', 'max:250'],
                'files' => ['required', 'array', 'min:1', 'max:'.ScanIngest::MAX_FILES],
                'files.*' => ['file', 'max:'.(ScanIngest::MAX_BYTES / 1024)],
            ], ['files.required' => 'Envía al menos un archivo en «files[]».', 'files.max' => 'Hasta '.ScanIngest::MAX_FILES.' archivos por envío.', 'files.*.max' => 'Cada archivo puede pesar hasta 20 MB.']);
            if ($v->fails()) {
                return response()->json(['message' => $v->errors()->first(), 'errors' => $v->errors()], 422);
            }

            // El activo: el indicado (por su dirección o número) o el primer repositorio del proyecto.
            $ref = trim((string) $request->input('asset', ''));
            $asset = SecAsset::where('project_id', $project->id)->where('active', true)
                ->when($ref !== '', fn ($q) => ctype_digit($ref) ? $q->whereKey((int) $ref) : $q->where('ref', rtrim(preg_replace('/\.git$/', '', $ref) ?? $ref, '/')))
                ->when($ref === '', fn ($q) => $q->where('kind', 'repo'))
                ->orderBy('id')->first();
            if (! $asset) {
                return response()->json(['message' => $ref === '' ? 'El proyecto no tiene un activo de tipo repositorio: regístralo en Seguridad › Activos.' : 'No encontramos ese activo en el proyecto.'], 422);
            }

            $branch = $request->filled('branch') ? (string) $request->input('branch') : null;
            $pr = $request->filled('pr') ? (int) $request->input('pr') : null;
            $scope = ScanJob::scopeFor($asset, $branch, $pr);
            // D-SRV-2: lo que sube el script de un servidor (Trivy y Lynis desde dentro) queda como «servidor».
            $fromServer = $asset->kind === 'servidor';
            $job = ScanJob::create(['project_id' => $project->id, 'asset_id' => $asset->id, 'source' => $fromServer ? 'servidor' : 'ci', 'status' => 'procesando', 'ci_token_id' => $token->id, 'commit_sha' => $request->input('commit') ? strtolower($request->input('commit')) : null, 'branch' => $branch, 'scope' => $scope, 'pr_number' => $pr, 'source_branch' => $request->filled('source_branch') ? (string) $request->input('source_branch') : null, 'queued_at' => now(), 'started_at' => now()]);
            $job->appendLog(($fromServer ? 'Recibido desde dentro del servidor' : 'Recibido del CI')." con el token {$token->prefix}… · ".count($request->file('files')).' archivo(s)'
                .($scope === 'rama' ? ' · '.($pr ? "pull request #{$pr}" : "rama {$branch}").': no cambia los hallazgos de la rama principal' : ''));
            $job->save();
            $token->forceFill(['last_used_at' => now(), 'last_ip' => $request->ip()])->save();
            $ingest->store($job, $request->file('files'));

            return response()->json(['data' => ['scan' => $job->id, 'scope' => $scope], 'message' => $scope === 'rama' ? 'Resultados recibidos (escaneo de rama o pull request: se compara con la rama principal).' : 'Resultados recibidos.'], 202);
        });
    }

    /**
     * S28 (ENT-02 · compuerta en el repositorio del cliente): el paso opcional «Compuerta GestivaPro» de la plantilla
     * pregunta si el commit puede fusionarse. pass | fail | pending, con la lista de controles.
     */
    public function gate(Request $request, OrgContext $context): JsonResponse
    {
        $token = $this->token($request, $context);
        if (! $token) {
            return response()->json(['message' => 'Token de CI no válido, vencido o revocado.'], 401);
        }
        $data = $request->validate(['commit' => ['required', 'string', 'regex:/^[0-9a-fA-F]{40}$/'], 'pr' => ['nullable', 'integer', 'min:1']]);

        return $context->runForOrg($token->org_id, function () use ($token, $data): JsonResponse {
            $settings = DeliveryGate::settings($token->project_id);
            $delivery = Delivery::where('project_id', $token->project_id)
                ->when(! empty($data['pr']), fn ($q) => $q->where('pr_number', (int) $data['pr']), fn ($q) => $q->where('head_sha', strtolower($data['commit'])))
                ->orderByDesc('id')->first();
            if (! $settings->gate_enabled) {
                return response()->json(['data' => ['result' => 'pass', 'gate_enabled' => false, 'controls' => []], 'message' => 'La compuerta de entrega está apagada en este proyecto.']);
            }
            if (! $delivery || $delivery->head_sha !== strtolower($data['commit'])) {
                return response()->json(['data' => ['result' => 'pending', 'gate_enabled' => true, 'controls' => []], 'message' => 'Todavía no hay expediente para este commit (falta el escaneo).']);
            }
            $gate = app(DeliveryGate::class)->evaluate($delivery, refresh: false);
            $state = $delivery->fresh()->state;
            // La compuerta pasa solo con los controles en verde Y el expediente aprobado (ENT-03).
            $result = $gate['gate'] === 'fail' ? 'fail' : ($gate['gate'] === 'pass' && in_array($state, ['aprobado', 'fusionado', 'liberado'], true) ? 'pass' : 'pending');

            return response()->json(['data' => [
                'result' => $result,
                'gate_enabled' => true,
                'state' => $state,
                'controls' => collect($gate['controls'])->where('required', true)->map(fn ($c) => ['control' => $c['control'], 'result' => $c['result'], 'detail' => $c['detail']])->values(),
            ]]);
        });
    }

    /**
     * S29 (PRU-01): el CI envía los resultados de sus pruebas en JUnit XML, con el commit del PR (y el de fusión
     * temporal en «tested_commit», si corrió ahí), la suite y el entorno.
     */
    public function tests(Request $request, OrgContext $context, TestResults $results, Deliveries $deliveries): JsonResponse
    {
        $token = $this->token($request, $context);
        if (! $token) {
            return response()->json(['message' => 'Token de CI no válido, vencido o revocado.'], 401);
        }

        return $context->runForOrg($token->org_id, function () use ($request, $token, $results, $deliveries): JsonResponse {
            $project = Project::find($token->project_id);
            if (! $project || $project->isArchived()) {
                return response()->json(['message' => 'El proyecto no recibe resultados (archivado o en la papelera).'], 403);
            }
            $v = Validator::make($request->all(), [
                'commit' => ['required', 'string', 'regex:/^[0-9a-fA-F]{40}$/'],
                'tested_commit' => ['nullable', 'string', 'regex:/^[0-9a-fA-F]{40}$/'],
                'pr' => ['nullable', 'integer', 'min:1'],
                'branch' => ['nullable', 'string', 'max:250'],
                'source_branch' => ['nullable', 'string', 'max:250'],
                'suite' => ['nullable', 'string', 'max:120'],
                'environment' => ['nullable', 'string', 'max:60'],
                'file' => ['required', 'file', 'max:'.(TestResults::MAX_BYTES / 1024)],
            ], ['file.required' => 'Envía el JUnit XML en «file».', 'file.max' => 'El archivo de pruebas puede pesar hasta 20 MB.', 'commit.regex' => 'El commit son 40 caracteres hexadecimales.']);
            if ($v->fails()) {
                return response()->json(['message' => $v->errors()->first(), 'errors' => $v->errors()], 422);
            }
            $run = $results->ingest($project, (string) file_get_contents($request->file('file')->getRealPath()), [
                'commit' => $request->input('commit'), 'tested_commit' => $request->input('tested_commit'), 'suite' => $request->input('suite'), 'environment' => $request->input('environment'),
            ]);
            $asset = SecAsset::where('project_id', $project->id)->where('kind', 'repo')->where('active', true)->orderBy('id')->first();
            $delivery = $asset ? $deliveries->fromTests($run, $asset, $request->filled('pr') ? (int) $request->input('pr') : null, $request->input('source_branch'), $request->input('branch')) : null;
            $token->forceFill(['last_used_at' => now(), 'last_ip' => $request->ip()])->save();

            return response()->json(['data' => ['run' => $run->id, 'totals' => $run->totals, 'delivery' => $delivery?->id], 'message' => 'Resultados de pruebas recibidos.'], 202);
        });
    }

    /**
     * S34b (ARQ-01, DT-20): el CI envía la salida JSON de «oasdiff changelog» (o «breaking») entre el OpenAPI de la rama
     * base y el del PR. Se guarda por commit y se vuelve a evaluar el expediente de ese commit (control contrato_api).
     */
    public function contract(Request $request, OrgContext $context): JsonResponse
    {
        $token = $this->token($request, $context);
        if (! $token) {
            return response()->json(['message' => 'Token de CI no válido, vencido o revocado.'], 401);
        }

        return $context->runForOrg($token->org_id, function () use ($request, $token): JsonResponse {
            $project = Project::find($token->project_id);
            if (! $project || $project->isArchived()) {
                return response()->json(['message' => 'El proyecto no recibe resultados (archivado o en la papelera).'], 403);
            }
            if (Organization::find($token->org_id)?->isReadOnly()) {
                return response()->json(['message' => 'La cuenta de la organización está en solo lectura: no recibe resultados hasta regularizar el pago.'], 423);
            }
            $v = Validator::make($request->all(), [
                'commit' => ['required', 'string', 'regex:/^[0-9a-fA-F]{40}$/'],
                'pr' => ['nullable', 'integer', 'min:1'],
                'file' => ['required', 'file', 'max:2048'],
            ], ['file.required' => 'Envía la salida JSON de oasdiff en «file».', 'commit.regex' => 'El commit son 40 caracteres hexadecimales.']);
            if ($v->fails()) {
                return response()->json(['message' => $v->errors()->first(), 'errors' => $v->errors()], 422);
            }
            $data = json_decode((string) file_get_contents($request->file('file')->getRealPath()), true, 64);
            if (! is_array($data) || ($data !== [] && ! array_is_list($data))) {
                return response()->json(['message' => 'El archivo no es la salida JSON de oasdiff (una lista de cambios).'], 422);
            }
            $changes = [];
            foreach (array_slice($data, 0, 2000) as $c) {
                if (is_array($c)) {
                    $changes[] = ['id' => mb_substr((string) ($c['id'] ?? ''), 0, 120), 'text' => mb_substr((string) ($c['text'] ?? ''), 0, 500), 'level' => (int) ($c['level'] ?? 1), 'operation' => mb_substr((string) ($c['operation'] ?? ''), 0, 10), 'path' => mb_substr((string) ($c['path'] ?? ''), 0, 300)];
                }
            }
            $commit = strtolower((string) $request->input('commit'));
            $check = ApiContractCheck::create(['project_id' => $project->id, 'commit_sha' => $commit, 'pr_number' => $request->filled('pr') ? (int) $request->input('pr') : null, 'breaking' => collect($changes)->where('level', 3)->count(), 'changes' => $changes, 'ci_token_id' => $token->id]);
            foreach (Delivery::where('project_id', $project->id)->where('head_sha', $commit)->whereNotIn('state', Delivery::FINAL)->get() as $delivery) {
                app(DeliveryGate::class)->evaluate($delivery, refresh: false);
            }
            $token->forceFill(['last_used_at' => now(), 'last_ip' => $request->ip()])->save();

            return response()->json(['data' => ['check' => $check->id, 'breaking' => $check->breaking], 'message' => $check->breaking ? "{$check->breaking} cambio(s) incompatible(s) en el OpenAPI." : 'Sin cambios incompatibles en el OpenAPI.'], 202);
        });
    }

    /** S25 (SEC-19): el CI consulta con su token si el escaneo que envió ya terminó. Solo ve los de su proyecto. */
    public function status(Request $request, OrgContext $context, int $scan): JsonResponse
    {
        $token = $this->token($request, $context);
        if (! $token) {
            return response()->json(['message' => 'Token de CI no válido, vencido o revocado.'], 401);
        }

        return $context->runForOrg($token->org_id, function () use ($token, $scan): JsonResponse {
            $job = ScanJob::where('project_id', $token->project_id)->where('source', 'ci')->find($scan);
            if (! $job) {
                return response()->json(['message' => 'No encontramos ese escaneo en el proyecto del token.'], 404);
            }
            $summary = (array) ($job->summary ?? []);

            return response()->json(['data' => [
                'scan' => $job->id,
                'status' => $job->status,
                'done' => in_array($job->status, ['terminado', 'fallo', 'cancelado'], true),
                'scope' => $job->scope,
                'pr' => $job->pr_number,
                'commit' => $job->commit_sha,
                'new' => (int) ($summary['nuevos'] ?? 0),
                'known' => (int) ($summary['repetidos'] ?? 0),
                'closed' => (int) ($summary['cerrados'] ?? 0),
                'gone' => (int) ($summary['ya_no_aparecen'] ?? 0),
                'error' => $job->error,
            ]]);
        });
    }

    private function token(Request $request, OrgContext $context): ?CiToken
    {
        $plain = (string) $request->bearerToken();
        $token = str_starts_with($plain, 'tfc_') ? $context->runAsSystem(fn () => CiToken::where('token_hash', hash('sha256', $plain))->first()) : null;

        return $token && $token->isUsable() ? $token : null;
    }
}

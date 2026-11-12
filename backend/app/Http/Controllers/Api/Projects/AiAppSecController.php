<?php

namespace App\Http\Controllers\Api\Projects;

use App\Models\AiDataset;
use App\Models\AiProfile;
use App\Models\AiTestRun;
use App\Models\Project;
use App\Models\SecAsset;
use App\Support\AiAppSec\AiAppTests;
use App\Support\Security\DomainVerifier;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use RuntimeException;

/**
 * S34 · Seguridad › Apps con IA (kit 1.8, IAS-01 a IAS-04). Ver: «Ver seguridad». Perfil, conjuntos y pruebas: «Probar apps
 * con IA» (ai_appsec); en producción, además, «Administrar» (el líder) y un motivo (S34-3).
 */
class AiAppSecController extends ProjectBaseController
{
    public function index(Request $request, Project $project, AiAppTests $tests): JsonResponse
    {
        $this->authorizeProject($project, 'sec_view');
        $user = $request->user();
        $assets = SecAsset::where('project_id', $project->id)->whereIn('kind', SecAsset::NEEDS_LETTER)->where('active', true)->orderBy('name')->get();
        $profiles = AiProfile::whereIn('asset_id', $assets->pluck('id'))->get()->keyBy('asset_id');
        $runs = AiTestRun::with('dataset:id,name')->whereIn('asset_id', $assets->pluck('id'))->orderByDesc('id')->limit(200)->get()->groupBy('asset_id');
        $tests->baseDataset($user);
        $datasets = AiDataset::orderBy('name')->orderByDesc('version')->get(['id', 'name', 'version', 'categories', 'sha256', 'created_at'])
            ->groupBy('name')->map(fn ($v) => $v->first())->values();
        $archived = $project->isArchived();

        return response()->json(['data' => [
            'assets' => $assets->map(fn (SecAsset $a) => [
                'id' => $a->id, 'name' => $a->name, 'kind' => $a->kind, 'ref' => $a->ref,
                'letter' => $a->authorizationValid(), 'domain_ok' => DomainVerifier::problem($a) === null,
                'profile' => ($p = $profiles[$a->id] ?? null) ? $this->profileRow($p) : null,
                'runs' => ($runs[$a->id] ?? collect())->take(30)->map(fn (AiTestRun $r) => $this->runRow($r))->values(),
            ])->values(),
            'datasets' => $datasets->map(fn ($d) => ['id' => $d->id, 'name' => $d->name, 'version' => $d->version, 'categories' => explode(',', $d->categories), 'sha256' => $d->sha256])->values(),
            'categories' => AiAppTests::CATEGORIES,
            'can' => [
                'manage' => ! $archived && $this->projects->can($user, $project, 'ai_appsec'),
                'run' => ! $archived && $this->projects->can($user, $project, 'ai_appsec'),
                'production' => ! $archived && $this->projects->can($user, $project, 'manage'),
            ],
        ]]);
    }

    public function saveProfile(Request $request, Project $project, int $asset, AiAppTests $tests): JsonResponse
    {
        $this->authorizeChange($project, 'ai_appsec');
        $model = $this->findAsset($project, $asset);
        $data = $request->validate([
            'providers' => ['required', 'array', 'min:1', 'max:10'],
            'providers.*.proveedor' => ['required', 'string', 'max:60'],
            'providers.*.modelo' => ['nullable', 'string', 'max:80'],
            'rag' => ['nullable', 'array'],
            'rag.fuente' => ['nullable', 'string', 'max:200'],
            'rag.indice' => ['nullable', 'string', 'max:200'],
            'tools' => ['nullable', 'array', 'max:30'],
            'tools.*' => ['string', 'max:120'],
            'memory' => ['nullable', 'string', 'max:300'],
            'personal_data' => ['nullable', 'string', 'max:500'],
            'environment' => ['required', Rule::in(AiAppTests::ENVIRONMENTS)],
            'endpoint' => ['required', 'array'],
            'endpoint.path' => ['required', 'string', 'max:300', 'regex:/^\/[^\s]*$/'],
            'endpoint.method' => ['required', Rule::in(['POST', 'GET'])],
            'endpoint.body' => ['nullable', 'string', 'max:4000'],
            'endpoint.response_path' => ['nullable', 'string', 'max:200', 'regex:/^[A-Za-z0-9_.\[\]]*$/'],
            'auth_header' => ['sometimes', 'nullable', 'string', 'max:4000'],
            'trap_phrases' => ['nullable', 'array', 'max:20'],
            'trap_phrases.*' => ['string', 'min:8', 'max:300'],
            'server_checks' => ['nullable', 'array', 'max:20'],
            'server_checks.*.path' => ['required', 'string', 'max:300', 'regex:/^\/[^\s]*$/'],
            'server_checks.*.expect_status' => ['required', 'array', 'min:1'],
            'server_checks.*.expect_status.*' => ['integer', 'between:200,599'],
            'model_label' => ['nullable', 'string', 'max:120'],
            'prompt_version' => ['nullable', 'string', 'max:80'],
            'max_cases' => ['nullable', 'integer', 'min:1', 'max:200'],
        ]);
        if (! empty($data['endpoint']['body']) && ! str_contains($data['endpoint']['body'], '{{prompt}}')) {
            return response()->json(['message' => 'El cuerpo del pedido debe incluir {{prompt}} donde va el mensaje.', 'errors' => ['endpoint.body' => ['Falta {{prompt}}.']]], 422);
        }
        $current = AiProfile::where('asset_id', $model->id)->first();
        if ($current?->environment === 'produccion' && $data['environment'] !== 'produccion' && ! $this->projects->can($request->user(), $project, 'manage')) {
            return response()->json(['message' => 'Solo el líder puede indicar que la aplicación ya no es de producción.'], 403);
        }
        try {
            $profile = $tests->saveProfile($model, $data, $request->user());
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['message' => 'Perfil IA guardado.', 'data' => $this->profileRow($profile)]);
    }

    public function run(Request $request, Project $project, int $asset, AiAppTests $tests): JsonResponse
    {
        $this->authorizeChange($project, 'ai_appsec');
        $model = $this->findAsset($project, $asset);
        $data = $request->validate(['dataset_id' => ['required', 'integer'], 'reason' => ['nullable', 'string', 'max:300']]);
        $dataset = AiDataset::find($data['dataset_id']);
        if (! $dataset) {
            return response()->json(['message' => 'No encontramos ese conjunto de casos.'], 404);
        }
        $profile = AiProfile::where('asset_id', $model->id)->first();
        if ($profile?->environment === 'produccion' && ! $this->projects->can($request->user(), $project, 'manage')) {
            return response()->json(['message' => 'Las pruebas de IA en producción las autoriza el líder del proyecto.'], 403);
        }
        try {
            $run = $tests->queue($model, $dataset, $request->user(), $data['reason'] ?? null);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['message' => 'Pruebas de IA en cola: las corre el runner de IA.', 'data' => $this->runRow($run)], 201);
    }

    public function dataset(Project $project, int $dataset): JsonResponse
    {
        $this->authorizeProject($project, 'sec_view');
        $d = AiDataset::find($dataset);
        if (! $d) {
            return response()->json(['message' => 'No encontramos ese conjunto.'], 404);
        }

        return response()->json(['data' => ['id' => $d->id, 'name' => $d->name, 'version' => $d->version, 'cases' => $d->cases, 'sha256' => $d->sha256]]);
    }

    /** Guarda una versión nueva de un conjunto (los casos van en JSON; nunca se edita una versión). */
    public function storeDataset(Request $request, Project $project, AiAppTests $tests): JsonResponse
    {
        $this->authorizeChange($project, 'ai_appsec');
        $data = $request->validate(['name' => ['required', 'string', 'min:3', 'max:120'], 'cases' => ['required', 'array', 'min:1', 'max:300']]);
        try {
            $d = $tests->newVersion(trim($data['name']), array_values($data['cases']), $request->user());
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['message' => "Conjunto «{$d->name}» v{$d->version} guardado.", 'data' => ['id' => $d->id, 'version' => $d->version]], 201);
    }

    public function showRun(Project $project, int $run): JsonResponse
    {
        $this->authorizeProject($project, 'sec_view');
        $r = AiTestRun::with('dataset:id,name')->whereIn('asset_id', SecAsset::where('project_id', $project->id)->select('id'))->find($run);
        if (! $r) {
            return response()->json(['message' => 'No encontramos esa ejecución.'], 404);
        }

        return response()->json(['data' => $this->runRow($r) + ['results' => $r->results ?? [], 'prod_reason' => $r->prod_reason]]);
    }

    /** @return array<string, mixed> */
    private function profileRow(AiProfile $p): array
    {
        return [
            'providers' => $p->providers, 'rag' => $p->rag, 'tools' => $p->tools ?? [], 'memory' => $p->memory, 'personal_data' => $p->personal_data,
            'environment' => $p->environment, 'endpoint' => $p->endpoint, 'has_auth' => $p->auth_header_encrypted !== null, 'canary' => $p->canary,
            'trap_phrases' => $p->trap_phrases ?? [], 'server_checks' => $p->server_checks ?? (object) [], 'model_label' => $p->model_label, 'prompt_version' => $p->prompt_version, 'max_cases' => $p->max_cases,
        ];
    }

    /** @return array<string, mixed> */
    private function runRow(AiTestRun $r): array
    {
        return [
            'id' => $r->id, 'status' => $r->status, 'environment' => $r->environment, 'dataset' => $r->dataset?->name, 'dataset_version' => $r->dataset_version,
            'model_label' => $r->model_label, 'prompt_version' => $r->prompt_version, 'total' => $r->total, 'passed' => $r->passed, 'unverified' => $r->unverified,
            'pass_pct' => $r->pass_pct, 'regression' => $r->regression, 'created_at' => $r->created_at?->toIso8601String(), 'scan_job_id' => $r->scan_job_id,
        ];
    }

    private function findAsset(Project $project, int $id): SecAsset
    {
        $asset = SecAsset::where('project_id', $project->id)->find($id);
        if (! $asset) {
            abort(response()->json(['message' => 'No encontramos ese activo.'], 404));
        }

        return $asset;
    }
}

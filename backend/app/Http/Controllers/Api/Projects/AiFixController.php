<?php

namespace App\Http\Controllers\Api\Projects;

use App\Models\AiFixRequest;
use App\Models\AiReviewer;
use App\Models\Project;
use App\Models\Repository;
use App\Support\Ai\AiFixes;
use App\Support\Ai\Independence;
use App\Support\Ai\Providers;
use App\Support\Ai\Supervisor;
use App\Support\Audit\AuditLogger;
use App\Support\Code\GitHubException;
use App\Support\Projects\ProjectAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use RuntimeException;

/**
 * S50 (COR-01, COR-02) · Correcciones con IA del proyecto: la lista (Seguridad › Correcciones IA), estimar y pedir una
 * corrección para un hallazgo o una observación confirmada, cerrarla sin fusionar (con «aprender») y la casilla del
 * repositorio «Permitir correcciones con IA». Ver la lista: quien ve la seguridad; pedir y cerrar: «Proponer corrección
 * con IA»; la casilla: quien administra el proyecto.
 */
class AiFixController extends ProjectBaseController
{
    public function __construct(ProjectAccess $projects, private readonly AiFixes $fixes, private readonly AuditLogger $audit)
    {
        parent::__construct($projects);
    }

    public function index(Request $request, Project $project): JsonResponse
    {
        $this->authorizeProject($project, 'sec_view');
        $user = $request->user();
        $rows = AiFixRequest::where('project_id', $project->id)->with('requester:id,name')->orderByDesc('id')->limit(200)->get();
        $repo = Repository::where('project_id', $project->id)->first();
        $generators = Independence::generators($project->id);

        return response()->json(['data' => [
            'rows' => $rows->map(fn (AiFixRequest $f) => $this->row($f))->values(),
            'stats' => ['proposed' => $rows->whereIn('status', ['pr_abierto', 'fusionada', 'cerrada'])->count(), 'merged' => $rows->where('status', 'fusionada')->count()],
            'repository' => $repo ? ['full_name' => $repo->fullName(), 'has_token' => $repo->hasToken(), 'can_write' => (bool) $repo->token_can_write, 'enabled' => (bool) (($repo->options ?? [])['ai_fix'] ?? false)] : null,
            'can_request' => $this->projects->can($user, $project, 'ai_fix_request') && ! $project->isArchived(),
            'can_toggle' => $this->projects->can($user, $project, 'manage') && ! $project->isArchived(),
            'limits' => $this->fixes->limits() + ['per_day' => AiFixes::MAX_PER_DAY, 'file_kb' => AiFixes::MAX_FILE_BYTES / 1000],
            'reviewers' => AiReviewer::orderBy('id')->get()->filter(fn (AiReviewer $r) => $r->ready())->map(fn (AiReviewer $r) => $r->label() + [
                'programmer' => Independence::excludes($generators, (string) $r->provider, $r->model),
            ])->values(),
            'supervisor' => $this->supervisorLabel(),
        ]]);
    }

    public function estimate(Request $request, Project $project): JsonResponse
    {
        $this->authorizeChange($project, 'ai_fix_request');
        $data = $this->validated($request);
        try {
            $source = $this->fixes->source($project, $data['source_kind'], $data['source_id']);
            $repo = $this->fixes->repository($project);
            $this->fixes->assertCanRequest($project, $data['source_kind'], $data['source_id']);
            $provider = $this->fixes->provider($data['reviewer_id']);
            $estimate = $this->fixes->estimate($repo, $source, $provider);
        } catch (RuntimeException|GitHubException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['data' => $estimate + ['file' => $source['file'], 'title' => $source['title'], 'branch_from' => $repo->default_branch, 'limits' => $this->fixes->limits(),
            'ai' => ['provider' => Providers::LIST[$provider->provider]['label'] ?? $provider->provider, 'model' => $provider->model]]]);
    }

    public function store(Request $request, Project $project): JsonResponse
    {
        $this->authorizeChange($project, 'ai_fix_request');
        $request->validate(['confirm' => ['accepted']], ['confirm.accepted' => 'Confirma la estimación antes de pedir la corrección.']);
        $data = $this->validated($request);
        try {
            $fix = $this->fixes->request($project, $data['source_kind'], $data['source_id'], $data['reviewer_id'], $request->user());
        } catch (RuntimeException|GitHubException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['data' => $this->row($fix->fresh()->load('requester:id,name')), 'message' => 'Corrección pedida: la IA la escribe en segundo plano y abre el pull request. La ves en Seguridad › Correcciones IA.'], 201);
    }

    public function close(Request $request, Project $project, int $fix): JsonResponse
    {
        $this->authorizeChange($project, 'ai_fix_request');
        $row = AiFixRequest::where('project_id', $project->id)->findOrFail($fix);
        $data = $request->validate(['reason' => ['required', 'string', 'min:10', 'max:1000'], 'learn' => ['boolean']], ['reason.min' => 'Escribe el motivo (al menos 10 caracteres).', 'reason.required' => 'Escribe el motivo.']);
        try {
            $this->fixes->close($row, $data['reason'], (bool) ($data['learn'] ?? false), $request->user());
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['data' => $this->row($row->fresh()->load('requester:id,name')), 'message' => ($data['learn'] ?? false) ? 'Cerrada. Quedó un borrador en Errores recurrentes para aprender de esto.' : 'Cerrada.']);
    }

    /** «Permitir correcciones con IA» en el repositorio (decisión S50-1). */
    public function toggle(Request $request, Project $project): JsonResponse
    {
        $this->authorizeChange($project, 'manage');
        $data = $request->validate(['enabled' => ['required', 'boolean']]);
        $repo = Repository::where('project_id', $project->id)->first();
        if (! $repo) {
            return response()->json(['message' => 'Primero conecta el repositorio en Código › Conexión.'], 422);
        }
        if ($data['enabled'] && ! $repo->token_can_write) {
            return response()->json(['message' => 'El token del repositorio solo lee. Dale permiso «Contents: Read and write» y «Pull requests: Read and write» en GitHub y vuelve a conectarlo.'], 422);
        }
        $repo->forceFill(['options' => array_merge($repo->options ?? [], ['ai_fix' => (bool) $data['enabled']])])->save();
        $this->audit->record('code.ai_fix', ($data['enabled'] ? 'Permitió' : 'Apagó').' las correcciones con IA en el repositorio '.$repo->fullName(), $project);

        return response()->json(['data' => ['enabled' => (bool) $data['enabled']], 'message' => $data['enabled'] ? 'Correcciones con IA permitidas en este repositorio.' : 'Correcciones con IA apagadas.']);
    }

    /** @return array{source_kind: string, source_id: int, reviewer_id: int|null} */
    private function validated(Request $request): array
    {
        $data = $request->validate([
            'source_kind' => ['required', Rule::in(AiFixRequest::SOURCES)],
            'source_id' => ['required', 'integer', 'min:1'],
            'reviewer_id' => ['nullable', 'integer', 'min:1'],
        ]);

        return ['source_kind' => $data['source_kind'], 'source_id' => (int) $data['source_id'], 'reviewer_id' => isset($data['reviewer_id']) ? (int) $data['reviewer_id'] : null];
    }

    /** @return array<string, mixed> */
    private function row(AiFixRequest $f): array
    {
        return [
            'id' => $f->id, 'status' => $f->status, 'status_label' => AiFixRequest::STATUSES[$f->status] ?? $f->status, 'source_kind' => $f->source_kind, 'source_id' => $f->source_id,
            'finding_id' => $f->finding_id, 'title' => $f->title, 'summary' => $f->summary, 'risks' => $f->risks, 'test_plan' => $f->test_plan, 'files' => $f->files ?? [],
            'lines_changed' => $f->lines_changed, 'branch' => $f->branch, 'pr_number' => $f->pr_number, 'pr_url' => $f->pr_url,
            'ai' => ['provider' => Providers::LIST[$f->ai_provider]['label'] ?? $f->ai_provider, 'model' => $f->ai_model],
            'tokens' => (int) $f->input_tokens + (int) $f->output_tokens, 'error' => $f->error, 'close_reason' => $f->close_reason, 'learned' => $f->learned,
            'defect_pattern_id' => $f->defect_pattern_id, 'requested_by' => $f->requester?->name, 'created_at' => $f->created_at?->toIso8601String(),
            'merged_at' => $f->merged_at?->toIso8601String(), 'closed_at' => $f->closed_at?->toIso8601String(),
        ];
    }

    /** @return array{provider: string, model: string}|null */
    private function supervisorLabel(): ?array
    {
        try {
            $p = Supervisor::provider('supervisor');

            return ['provider' => Providers::LIST[$p->provider]['label'] ?? (string) $p->provider, 'model' => (string) $p->model];
        } catch (RuntimeException) {
            return null;
        }
    }
}

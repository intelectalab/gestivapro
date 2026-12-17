<?php

namespace App\Http\Controllers\Api\Projects;

use App\Jobs\SyncRepository;
use App\Models\CiRun;
use App\Models\IssueCodeLink;
use App\Models\Project;
use App\Models\RepoCommit;
use App\Models\RepoPullRequest;
use App\Models\RepoRelease;
use App\Models\Repository;
use App\Models\Version;
use App\Models\WorkflowState;
use App\Support\Audit\AuditLogger;
use App\Support\Code\Dora;
use App\Support\Code\GitHubClient;
use App\Support\Code\GitHubException;
use App\Support\Code\RepoSync;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Proyecto · Código (GitHub): evaluación (DORA), pull requests, commits, CI, releases,
 * contribuidores y conexión. Ver exige «Ver código»; conectar, «Administrar».
 * El token nunca se devuelve: solo sus últimos 4 caracteres.
 */
class CodeController extends ProjectBaseController
{
    public function overview(Project $project, Dora $dora): JsonResponse
    {
        $this->authorizeProject($project, 'code_view');
        $repo = Repository::where('project_id', $project->id)->first();
        $prs = $repo ? RepoPullRequest::where('repository_id', $repo->id)->orderByDesc('number')->limit(5)->get() : collect();

        return response()->json(['data' => [
            'repository' => $this->repoSummary($repo),
            'dora' => $dora->metrics($project, $repo),
            'pull_requests' => $this->prRows($project, $repo, $prs),
        ]]);
    }

    public function commits(Project $project): JsonResponse
    {
        $this->authorizeProject($project, 'code_view');
        $repo = Repository::where('project_id', $project->id)->first();
        $commits = $repo ? RepoCommit::where('repository_id', $repo->id)->orderByDesc('committed_at')->limit(100)->get() : collect();
        $keys = $this->issueKeys($project, 'commit_id', $commits->pluck('id'));

        return response()->json(['data' => [
            'repository' => $this->repoSummary($repo),
            'commits' => $commits->map(fn (RepoCommit $c) => [
                'sha' => $c->sha,
                'short' => substr($c->sha, 0, 7),
                'message' => $c->message,
                'author' => $c->author_name ?: $c->author_login,
                'at' => $c->committed_at?->toIso8601String(),
                'url' => $c->url,
                'issues' => $keys[$c->id] ?? [],
            ])->values(),
        ]]);
    }

    public function pullRequests(Project $project): JsonResponse
    {
        $this->authorizeProject($project, 'code_view');
        $repo = Repository::where('project_id', $project->id)->first();
        $prs = $repo ? RepoPullRequest::where('repository_id', $repo->id)->orderByDesc('number')->limit(100)->get() : collect();

        return response()->json(['data' => ['repository' => $this->repoSummary($repo), 'pull_requests' => $this->prRows($project, $repo, $prs)]]);
    }

    public function ci(Project $project): JsonResponse
    {
        $this->authorizeProject($project, 'code_view');
        $repo = Repository::where('project_id', $project->id)->first();
        $runs = $repo ? CiRun::where('repository_id', $repo->id)->orderByDesc('started_at')->orderByDesc('number')->limit(50)->get() : collect();

        return response()->json(['data' => [
            'repository' => $this->repoSummary($repo),
            'runs' => $runs->map(fn (CiRun $r) => [
                'id' => $r->id,
                'number' => $r->number,
                'name' => $r->name,
                'branch' => $r->branch,
                'steps' => $r->steps ?? [],
                'result' => $r->result,
                'summary' => $r->summary,
                'duration_seconds' => $r->duration_seconds,
                'at' => $r->started_at?->toIso8601String(),
                'url' => $r->url,
            ])->values(),
        ]]);
    }

    public function releases(Project $project): JsonResponse
    {
        $this->authorizeProject($project, 'code_view');
        $repo = Repository::where('project_id', $project->id)->first();
        $releases = $repo ? RepoRelease::with('version:id,name')->where('repository_id', $repo->id)->orderByDesc('published_at')->limit(50)->get() : collect();

        return response()->json(['data' => [
            'repository' => $this->repoSummary($repo),
            'releases' => $releases->map(fn (RepoRelease $r) => [
                'id' => $r->id,
                'tag' => $r->tag,
                'name' => $r->name,
                'at' => $r->published_at?->toIso8601String(),
                'url' => $r->url,
                'version' => $r->version?->only(['id', 'name']),
                'version_manual' => $r->version_manual,
            ])->values(),
            'versions' => Version::where('project_id', $project->id)->orderByDesc('id')->get(['id', 'name']),
        ]]);
    }

    /** Corrige a mano la versión del proyecto que corresponde a un release. */
    public function updateRelease(Request $request, Project $project, int $release): JsonResponse
    {
        $this->authorizeChange($project, 'manage');
        $repo = Repository::where('project_id', $project->id)->firstOrFail();
        $model = RepoRelease::where('repository_id', $repo->id)->findOrFail($release);
        $data = $request->validate(['version_id' => ['nullable', 'integer']]);
        if (! empty($data['version_id']) && ! Version::where('project_id', $project->id)->whereKey($data['version_id'])->exists()) {
            return response()->json(['message' => 'Esa versión no es de este proyecto.', 'errors' => ['version_id' => ['Esa versión no es de este proyecto.']]], 422);
        }
        $model->forceFill(['version_id' => $data['version_id'] ?? null, 'version_manual' => true])->save();

        return response()->json(['message' => "Release {$model->tag} enlazado."]);
    }

    public function contributors(Project $project): JsonResponse
    {
        $this->authorizeProject($project, 'code_view');
        $repo = Repository::where('project_id', $project->id)->first();
        $people = [];
        if ($repo) {
            $from = now()->subDays(30);
            $add = function (?string $login, ?string $name, string $field) use (&$people): void {
                $key = Str::lower($login ?: $name ?: '?');
                $people[$key] ??= ['name' => $name ?: $login ?: '?', 'login' => $login, 'commits' => 0, 'pull_requests' => 0, 'reviews' => 0];
                $people[$key][$field]++;
            };
            foreach (RepoCommit::where('repository_id', $repo->id)->where('committed_at', '>=', $from)->get(['author_login', 'author_name']) as $c) {
                $add($c->author_login, $c->author_name, 'commits');
            }
            foreach (RepoPullRequest::where('repository_id', $repo->id)->get(['author_login', 'opened_at', 'reviews']) as $pr) {
                if ($pr->opened_at?->gte($from)) {
                    $add($pr->author_login, null, 'pull_requests');
                }
                foreach ($pr->reviews ?? [] as $r) {
                    if (! empty($r['at']) && now()->parse($r['at'])->gte($from)) {
                        $add($r['login'], null, 'reviews');
                    }
                }
            }
        }

        return response()->json(['data' => [
            'repository' => $this->repoSummary($repo),
            'people' => collect($people)->sortByDesc('commits')->values(),
        ]]);
    }

    public function connection(Project $project): JsonResponse
    {
        $this->authorizeProject($project, 'manage');
        $repo = Repository::where('project_id', $project->id)->first();

        return response()->json(['data' => [
            'repository' => $repo ? [
                'full_name' => $repo->fullName(),
                'default_branch' => $repo->default_branch,
                'has_token' => $repo->hasToken(),
                'token_hint' => $repo->token_hint,
                'token_can_write' => $repo->token_can_write,
                'options' => [
                    'branch_state_id' => $repo->option('branch_state_id'),
                    'pr_open_state_id' => $repo->option('pr_open_state_id'),
                    'pr_merged_state_id' => $repo->option('pr_merged_state_id'),
                    'ai_fix' => (bool) (($repo->options ?? [])['ai_fix'] ?? false),
                ],
                'large_pr_lines' => $repo->large_pr_lines,
                'sync_enabled' => $repo->sync_enabled,
                'last_synced_at' => $repo->last_synced_at?->toIso8601String(),
                'last_sync_error' => $repo->last_sync_error,
                'hook_url' => url('/api/github/webhook/'.$repo->hook_token),
                'has_hook_secret' => ! empty($repo->getRawOriginal('hook_secret_encrypted')),
                'last_hook_at' => $repo->last_hook_at?->toIso8601String(),
            ] : null,
            'states' => WorkflowState::where('project_id', $project->id)->orderBy('position')->get(['id', 'name']),
        ]]);
    }

    /**
     * Conecta o cambia el repositorio. El token se prueba contra GitHub antes de guardarlo.
     * Si cambia el repositorio, se borra lo leído del anterior.
     */
    public function connect(Request $request, Project $project, RepoSync $sync, AuditLogger $audit): JsonResponse
    {
        $this->authorizeChange($project, 'manage');
        $repo = Repository::where('project_id', $project->id)->first();
        $data = $request->validate([
            'repository' => ['required', 'string', 'max:201', 'regex:/^[A-Za-z0-9-]{1,100}\/[A-Za-z0-9._-]{1,100}$/'],
            'token' => [$repo?->hasToken() ? 'nullable' : 'required', 'string', 'min:20', 'max:255', 'regex:/^[A-Za-z0-9_]+$/'],
            'branch_state_id' => ['nullable', 'integer'],
            'pr_open_state_id' => ['nullable', 'integer'],
            'pr_merged_state_id' => ['nullable', 'integer'],
            'large_pr_lines' => ['nullable', 'integer', 'min:50', 'max:5000'],
            'sync_enabled' => ['boolean'],
        ], [
            'repository.regex' => 'Escribe el repositorio como dueño/nombre, por ejemplo gsc/portal-pagos.',
            'token.required' => 'Pega el token de GitHub del repositorio.',
            'token.regex' => 'El token solo tiene letras, números y guiones bajos (empieza con github_pat_ o ghp_).',
        ]);

        $stateIds = WorkflowState::where('project_id', $project->id)->pluck('id')->all();
        foreach (['branch_state_id', 'pr_open_state_id', 'pr_merged_state_id'] as $key) {
            if (! empty($data[$key]) && ! in_array((int) $data[$key], $stateIds, true)) {
                return response()->json(['message' => 'Ese estado no es de este proyecto.', 'errors' => [$key => ['Ese estado no es de este proyecto.']]], 422);
            }
        }

        [$owner, $name] = explode('/', $data['repository']);
        $token = ! empty($data['token']) ? $data['token'] : ($repo && $repo->fullName() === $data['repository'] ? (string) $repo->token_encrypted : null);
        if (! $token) {
            return response()->json(['message' => 'Al cambiar de repositorio, pega también su token.', 'errors' => ['token' => ['Al cambiar de repositorio, pega también su token.']]], 422);
        }

        try {
            $info = (new GitHubClient($token, $owner, $name))->repository();
        } catch (GitHubException $e) {
            return response()->json(['message' => $e->getMessage(), 'errors' => ['token' => [$e->getMessage()]]], 422);
        }

        if ($repo && Str::lower($repo->fullName()) !== Str::lower($data['repository'])) {
            $repo->delete(); // Se borra lo leído del repositorio anterior.
            $repo = null;
        }
        $repo ??= new Repository(['project_id' => $project->id, 'hook_token' => Str::random(48)]);
        $repo->fill([
            'owner' => $owner,
            'name' => $name,
            'default_branch' => (string) ($info['default_branch'] ?? 'main'),
            'token_encrypted' => $token,
            'token_hint' => substr($token, -4),
            'token_can_write' => (bool) ($info['permissions']['push'] ?? false),
            'options' => array_map(fn ($v) => $v ? (int) $v : null, array_intersect_key($data, array_flip(['branch_state_id', 'pr_open_state_id', 'pr_merged_state_id'])) + ['branch_state_id' => null, 'pr_open_state_id' => null, 'pr_merged_state_id' => null])
                // S50 (COR-01): la casilla «Permitir correcciones con IA» se conserva al reconectar el mismo repositorio.
                + ['ai_fix' => (bool) (($repo->options ?? [])['ai_fix'] ?? false)],
            'large_pr_lines' => $data['large_pr_lines'] ?? $repo->large_pr_lines ?? 400,
            'sync_enabled' => $data['sync_enabled'] ?? true,
            'connected_by' => $request->user()->id,
        ])->save();
        $audit->record('code.connect', "Conectó el repositorio {$repo->fullName()} al proyecto {$project->key}", $project, null, ['repositorio' => $repo->fullName(), 'token' => '…'.$repo->token_hint]);

        $message = "Repositorio {$repo->fullName()} conectado.";
        if (! empty($data['branch_state_id']) && ! $repo->token_can_write) {
            $message .= ' Ojo: el token no puede escribir, así que no podrá crear ramas.';
        }
        try {
            $sync->sync($repo);
        } catch (GitHubException $e) {
            $message .= ' La primera lectura falló: '.$e->getMessage();
        }

        return response()->json(['message' => $message]);
    }

    public function disconnect(Project $project, AuditLogger $audit): JsonResponse
    {
        $this->authorizeChange($project, 'manage');
        $repo = Repository::where('project_id', $project->id)->firstOrFail();
        $repo->delete();
        $audit->record('code.disconnect', "Desconectó el repositorio {$repo->fullName()} del proyecto {$project->key}", $project);

        return response()->json(['message' => 'Repositorio desconectado. Se borró lo leído de GitHub.']);
    }

    public function sync(Project $project, RepoSync $sync): JsonResponse
    {
        $this->authorizeChange($project, 'code_view');
        $repo = Repository::where('project_id', $project->id)->first();
        if (! $repo || ! $repo->hasToken()) {
            return response()->json(['message' => 'Primero conecta el repositorio con un token en la pestaña Conexión.'], 422);
        }
        try {
            $s = $sync->sync($repo);
        } catch (GitHubException $e) {
            // D-38-2 · Si fue algo pasajero, se reintenta solo en la cola.
            if ($e->isTemporary()) {
                SyncRepository::dispatch($repo->org_id, $repo->id)->delay(now()->addMinutes(SyncRepository::RETRY_MINUTES[0]));

                return response()->json(['message' => $e->getMessage().' Se volverá a intentar solo en un minuto.'], 422);
            }

            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['message' => "Sincronizado: {$s['commits']} commits nuevos, {$s['pull_requests']} PR actualizados, {$s['runs']} ejecuciones, {$s['releases']} releases y {$s['deployments']} despliegues."]);
    }

    /** Crea (o cambia) el secreto del webhook entrante de GitHub. Se muestra una sola vez. */
    public function hookSecret(Project $project, AuditLogger $audit): JsonResponse
    {
        $this->authorizeChange($project, 'manage');
        $repo = Repository::where('project_id', $project->id)->firstOrFail();
        $secret = Str::random(40);
        $repo->forceFill(['hook_secret_encrypted' => $secret])->save();
        $audit->record('code.hook_secret', "Generó el secreto del webhook de GitHub del proyecto {$project->key}", $project);

        return response()->json(['data' => ['url' => url('/api/github/webhook/'.$repo->hook_token), 'secret' => $secret], 'message' => 'Secreto generado. Cópialo ahora: no se vuelve a mostrar.']);
    }

    /** @return array<string, mixed>|null */
    private function repoSummary(?Repository $repo): ?array
    {
        return $repo ? [
            'full_name' => $repo->fullName(),
            'default_branch' => $repo->default_branch,
            'url' => 'https://github.com/'.$repo->fullName(),
            'has_token' => $repo->hasToken(),
            'sync_enabled' => $repo->sync_enabled,
            'last_synced_at' => $repo->last_synced_at?->toIso8601String(),
            'last_sync_error' => $repo->last_sync_error,
            'large_pr_lines' => $repo->large_pr_lines,
        ] : null;
    }

    /**
     * @param  Collection<int, RepoPullRequest>  $prs
     * @return Collection<int, array<string, mixed>>
     */
    private function prRows(Project $project, ?Repository $repo, Collection $prs): Collection
    {
        $keys = $this->issueKeys($project, 'pull_request_id', $prs->pluck('id'));
        $ci = $repo ? CiRun::where('repository_id', $repo->id)->whereIn('head_sha', $prs->pluck('head_sha')->filter())->orderByDesc('started_at')->get(['head_sha', 'result'])->unique('head_sha')->pluck('result', 'head_sha') : collect();

        return $prs->map(fn (RepoPullRequest $p) => [
            'number' => $p->number,
            'title' => $p->title,
            'author' => $p->author_name ?: $p->author_login,
            'state' => $p->state,
            'size' => $p->size(),
            'large' => $repo && $p->size() > $repo->large_pr_lines,
            'ci' => $ci[$p->head_sha] ?? null,
            'review_state' => $p->review_state,
            'at' => ($p->merged_at ?? $p->opened_at)?->toIso8601String(),
            'url' => $p->url,
            'issues' => $keys[$p->id] ?? [],
        ])->values();
    }

    /**
     * Claves de incidencia vinculadas a cada commit o PR.
     *
     * @param  Collection<int, int>  $ids
     * @return array<int, list<string>>
     */
    private function issueKeys(Project $project, string $column, Collection $ids): array
    {
        return IssueCodeLink::join('issues', 'issues.id', '=', 'issue_code_links.issue_id')
            ->whereIn("issue_code_links.$column", $ids)->whereNull('issues.deleted_at')
            ->orderBy('issues.number')
            ->get(["issue_code_links.$column as ref", 'issues.number'])
            ->groupBy('ref')
            ->map(fn ($rows) => $rows->map(fn ($r) => $project->key.'-'.$r->number)->values()->all())
            ->all();
    }
}

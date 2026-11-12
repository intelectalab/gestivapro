<?php

namespace App\Support\Code;

use App\Models\CiRun;
use App\Models\Delivery;
use App\Models\Deployment;
use App\Models\Environment;
use App\Models\Issue;
use App\Models\IssueCodeLink;
use App\Models\Project;
use App\Models\RepoCommit;
use App\Models\RepoPullRequest;
use App\Models\RepoRelease;
use App\Models\Repository;
use App\Models\WorkflowState;
use App\Support\Delivery\Deliveries;
use App\Support\Delivery\DeliveryGate;
use App\Support\Delivery\DeploymentRegistry;
use App\Support\Integrations\Webhooks;
use App\Support\Projects\Activities;
use App\Support\Projects\IssueService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Throwable;

/**
 * Trae de GitHub lo nuevo del repositorio de un proyecto (cada 5 minutos, con «Sincronizar ahora»
 * o cuando llega un aviso del webhook): commits de la rama principal, PR, ejecuciones del CI,
 * releases y despliegues. Vincula cada commit y PR con las incidencias cuya clave menciona y aplica
 * los automatismos que el proyecto activó.
 * Se guardan los últimos 90 días (y como máximo 500 commits), nunca el código.
 */
class RepoSync
{
    public const DAYS = 90;

    public const MAX_COMMITS = 500;

    private const MAX_PRS = 50;

    private const MAX_PR_DETAILS = 30;

    public function __construct(private readonly IssueService $issues, private readonly DeploymentRegistry $deployments) {}

    /** @return array{commits: int, pull_requests: int, runs: int, releases: int, deployments: int} */
    public function sync(Repository $repo): array
    {
        if (! $repo->hasToken()) {
            throw new GitHubException('Falta el token de GitHub del proyecto.');
        }
        $repo->loadMissing('project');
        $client = new GitHubClient((string) $repo->token_encrypted, $repo->owner, $repo->name);
        $since = $repo->last_synced_at ?? $repo->created_at ?? now();

        try {
            $info = $client->repository();
            $repo->forceFill([
                'default_branch' => (string) ($info['default_branch'] ?? $repo->default_branch),
                'token_can_write' => (bool) ($info['permissions']['push'] ?? $repo->token_can_write),
            ]);

            $summary = [
                'commits' => $this->commits($repo, $client),
                'pull_requests' => $this->pullRequests($repo, $client, $since),
                'runs' => $this->runs($repo, $client),
                'releases' => $this->releases($repo, $client, $since),
                'deployments' => $this->githubDeployments($repo, $client),
            ];
            $repo->forceFill(['last_synced_at' => now(), 'last_sync_error' => null])->save();

            return $summary;
        } catch (GitHubException $e) {
            $repo->forceFill(['last_sync_error' => Str::limit($e->getMessage(), 250)])->save();

            throw $e;
        }
    }

    private function commits(Repository $repo, GitHubClient $client): int
    {
        $items = $client->commits($repo->default_branch, now()->subDays(self::DAYS)->toIso8601String(), self::MAX_COMMITS);
        $new = 0;

        foreach ($items as $c) {
            $commit = RepoCommit::firstOrNew(['repository_id' => $repo->id, 'sha' => (string) $c['sha']]);
            if ($commit->exists) {
                continue;
            }
            $new++;
            $commit->fill([
                'message' => Str::limit(strtok((string) ($c['commit']['message'] ?? ''), "\n") ?: '(sin mensaje)', 250),
                'author_name' => Str::limit((string) ($c['commit']['author']['name'] ?? $c['author']['login'] ?? ''), 120, ''),
                'author_login' => $c['author']['login'] ?? null,
                'committed_at' => Carbon::parse($c['commit']['author']['date'] ?? $c['commit']['committer']['date'] ?? now()),
                'url' => Str::limit((string) ($c['html_url'] ?? ''), 255, '') ?: null,
            ])->save();
            $this->link($repo->project, $commit->message, fn (int $issueId) => ['issue_id' => $issueId, 'commit_id' => $commit->id]);
        }

        // Se conservan 90 días y los 500 más recientes.
        RepoCommit::where('repository_id', $repo->id)->where('committed_at', '<', now()->subDays(self::DAYS))->delete();
        $keep = RepoCommit::where('repository_id', $repo->id)->orderByDesc('committed_at')->limit(self::MAX_COMMITS)->pluck('id');
        RepoCommit::where('repository_id', $repo->id)->whereNotIn('id', $keep)->delete();

        return $new;
    }

    private function pullRequests(Repository $repo, GitHubClient $client, Carbon $since): int
    {
        $details = 0;
        $changed = 0;

        foreach ($client->pullRequests(self::MAX_PRS) as $p) {
            $updated = Carbon::parse($p['updated_at'] ?? now());
            if ($updated->lt(now()->subDays(self::DAYS))) {
                break;
            }
            $pr = RepoPullRequest::firstOrNew(['repository_id' => $repo->id, 'number' => (int) $p['number']]);
            if ($pr->exists && $pr->remote_updated_at?->eq($updated)) {
                continue;
            }
            if ($details >= self::MAX_PR_DETAILS) {
                break; // El resto llega en la próxima sincronización.
            }
            $details++;
            $changed++;

            $wasMerged = $pr->state === 'fusionado';
            $isNew = ! $pr->exists;
            $full = $client->pullRequest((int) $p['number']);
            $reviews = array_map(fn (array $r) => ['login' => $r['user']['login'] ?? '?', 'state' => (string) ($r['state'] ?? ''), 'at' => $r['submitted_at'] ?? null], $client->reviews((int) $p['number']));
            $state = ! empty($full['merged_at']) ? 'fusionado' : (($full['state'] ?? 'open') === 'closed' ? 'cerrado' : 'abierto');

            $pr->fill([
                'title' => Str::limit((string) ($full['title'] ?? ''), 250),
                'author_login' => $full['user']['login'] ?? null,
                'author_name' => $full['user']['login'] ?? null,
                'state' => $state,
                'head_branch' => Str::limit((string) ($full['head']['ref'] ?? ''), 250, '') ?: null,
                'head_sha' => $full['head']['sha'] ?? null,
                'additions' => (int) ($full['additions'] ?? 0),
                'deletions' => (int) ($full['deletions'] ?? 0),
                'reviews' => $reviews,
                'review_state' => $this->reviewState($reviews, $state),
                'url' => Str::limit((string) ($full['html_url'] ?? ''), 255, '') ?: null,
                'opened_at' => isset($full['created_at']) ? Carbon::parse($full['created_at']) : null,
                'merged_at' => isset($full['merged_at']) ? Carbon::parse($full['merged_at']) : null,
                'closed_at' => isset($full['closed_at']) ? Carbon::parse($full['closed_at']) : null,
                'remote_updated_at' => $updated,
            ])->save();

            $issueIds = $this->link($repo->project, $pr->title.' '.$pr->head_branch, fn (int $issueId) => ['issue_id' => $issueId, 'pull_request_id' => $pr->id]);

            // S28 (ENT-01): el PR abre o actualiza su expediente de entrega (con los autores de sus commits).
            try {
                $authors = $state === 'abierto' || Delivery::where('pr_number', $pr->number)->where('project_id', $repo->project_id)->exists()
                    ? array_map(fn (array $c) => (string) ($c['author']['login'] ?? $c['commit']['author']['email'] ?? ''), $client->pullCommits((int) $pr->number))
                    : [];
                $files = $state === 'abierto' && DeliveryGate::settings($repo->project_id)->gate_enabled
                    ? array_map(fn (array $f) => (string) ($f['filename'] ?? ''), $client->pullFiles((int) $pr->number)) : null;
                app(Deliveries::class)->fromPullRequest($repo, $pr, $full['base']['ref'] ?? null, [...$authors, (string) $pr->author_login], $files);
            } catch (Throwable $e) {
                report($e);
            }

            // Automatismos: solo por lo que pasó después de conectar (no por PR antiguos).
            if ($isNew && $state === 'abierto' && $pr->opened_at?->gt($since)) {
                $this->autoMove($repo, $issueIds, 'pr_open_state_id', "PR #{$pr->number} abierto");
            }
            if (! $wasMerged && $state === 'fusionado' && $pr->merged_at?->gt($since)) {
                $this->autoMove($repo, $issueIds, 'pr_merged_state_id', "PR #{$pr->number} fusionado");
            }
        }

        return $changed;
    }

    private function runs(Repository $repo, GitHubClient $client): int
    {
        $jobsRead = 0;
        $changed = 0;

        foreach ($client->workflowRuns(30) as $r) {
            $result = match (true) {
                ($r['status'] ?? '') !== 'completed' => 'en_curso',
                in_array($r['conclusion'] ?? '', ['success', 'neutral'], true) => 'correcto',
                in_array($r['conclusion'] ?? '', ['cancelled', 'skipped'], true) => 'cancelado',
                default => 'falla',
            };
            $run = CiRun::firstOrNew(['repository_id' => $repo->id, 'external_id' => (int) $r['id']]);
            if ($run->exists && $run->result === $result) {
                continue;
            }
            $changed++;
            $started = isset($r['run_started_at']) ? Carbon::parse($r['run_started_at']) : (isset($r['created_at']) ? Carbon::parse($r['created_at']) : null);
            $steps = $run->steps;
            if ($jobsRead < 10) {
                $jobsRead++;
                $steps = $client->runJobs((int) $r['id']);
            }
            $run->fill([
                'number' => (int) ($r['run_number'] ?? 0),
                'name' => Str::limit((string) ($r['name'] ?? ''), 150, '') ?: null,
                'branch' => Str::limit((string) ($r['head_branch'] ?? ''), 250, '') ?: null,
                'head_sha' => $r['head_sha'] ?? null,
                'result' => $result,
                'summary' => $result === 'falla' ? 'Falla' : null,
                'steps' => $steps,
                'duration_seconds' => $result !== 'en_curso' && $started && isset($r['updated_at']) ? max(0, (int) $started->diffInSeconds(Carbon::parse($r['updated_at']))) : null,
                'url' => Str::limit((string) ($r['html_url'] ?? ''), 255, '') ?: null,
                'started_at' => $started,
            ])->save();
        }

        return $changed;
    }

    private function releases(Repository $repo, GitHubClient $client, Carbon $since): int
    {
        $new = 0;
        foreach ($client->releases(30) as $r) {
            if (! empty($r['draft'])) {
                continue;
            }
            $release = RepoRelease::firstOrNew(['repository_id' => $repo->id, 'tag' => Str::limit((string) $r['tag_name'], 100, '')]);
            $isNew = ! $release->exists;
            $release->fill([
                'external_id' => (int) $r['id'],
                'name' => Str::limit((string) ($r['name'] ?? ''), 150, '') ?: null,
                'published_at' => isset($r['published_at']) ? Carbon::parse($r['published_at']) : null,
                'url' => Str::limit((string) ($r['html_url'] ?? ''), 255, '') ?: null,
            ]);
            if (! $release->version_manual) {
                $release->version_id = $this->deployments->versionFor($repo->project, $release->tag);
            }
            $release->save();

            if ($isNew) {
                $new++;
                if ($release->published_at?->gt($since)) {
                    Activities::log($repo->project, null, 'release.published', "Se publicó el release {$release->tag} en GitHub");
                    Webhooks::dispatch($repo->project, 'release.published', "Release {$release->tag} publicado en GitHub", ['tag' => $release->tag, 'url' => $release->url]);
                }
            }
        }

        return $new;
    }

    /** Despliegues que GitHub conoce (GitHub Deployments), en el entorno equivalente del proyecto. */
    private function githubDeployments(Repository $repo, GitHubClient $client): int
    {
        $environments = Environment::where('project_id', $repo->project_id)->get();
        $new = 0;

        foreach ($client->deployments(30) as $d) {
            $environment = $this->matchEnvironment($environments, (string) ($d['environment'] ?? ''));
            if (! $environment) {
                continue;
            }
            $statuses = $client->deploymentStatuses((int) $d['id']);
            $state = $statuses[0]['state'] ?? null;
            $status = match ($state) {
                'success' => 'correcto',
                'failure', 'error' => 'fallido',
                default => null,
            };
            if ($status === null) {
                continue;
            }

            $existing = Deployment::where('project_id', $repo->project_id)->where('source', 'github')->where('external_id', (string) $d['id'])->first();
            if ($existing) {
                if ($existing->status !== $status && $existing->status !== 'revertido') {
                    $existing->forceFill(['status' => $status, 'status_changed_at' => now()])->save();
                }

                continue;
            }
            $new++;
            $ref = (string) ($d['ref'] ?? '');
            $this->deployments->record($repo->project, $environment, [
                'version_label' => Str::limit($ref !== '' && ! preg_match('/^[0-9a-f]{40}$/', $ref) ? $ref : substr((string) ($d['sha'] ?? ''), 0, 7), 60, ''),
                'commit_sha' => preg_match('/^[0-9a-f]{40}$/i', (string) ($d['sha'] ?? '')) ? $d['sha'] : null,
                'source' => 'github',
                'external_id' => (string) $d['id'],
                'status' => $status,
                'deployed_by_name' => isset($d['creator']['login']) ? "GitHub · {$d['creator']['login']}" : 'GitHub',
                'deployed_at' => Carbon::parse($d['created_at'] ?? now()),
            ], null, false);
        }

        return $new;
    }

    /** @param  Collection<int, Environment>  $environments */
    private function matchEnvironment($environments, string $name): ?Environment
    {
        $n = Str::lower(Str::ascii(trim($name)));
        $kind = match (true) {
            in_array($n, ['production', 'prod', 'produccion', 'prd'], true) => 'produccion',
            in_array($n, ['staging', 'stage', 'stg', 'preprod', 'pre-produccion', 'qa'], true) => 'staging',
            in_array($n, ['development', 'dev', 'desarrollo'], true) => 'desarrollo',
            default => null,
        };

        return $environments->first(fn (Environment $e) => Str::lower(Str::ascii($e->name)) === $n)
            ?? ($kind ? $environments->firstWhere('kind', $kind) : null);
    }

    /**
     * Vincula con las incidencias del proyecto cuya clave aparece en el texto (PCL-87, pcl-87-rama…).
     *
     * @param  callable(int): array<string, int>  $row
     * @return list<int> ids de las incidencias mencionadas
     */
    private function link(Project $project, string $text, callable $row): array
    {
        preg_match_all('/(?<![A-Za-z0-9])'.preg_quote($project->key, '/').'-(\d{1,7})(?!\d)/i', $text, $m);
        $numbers = array_values(array_unique(array_map('intval', $m[1] ?? [])));
        if ($numbers === []) {
            return [];
        }

        $ids = Issue::where('project_id', $project->id)->whereIn('number', $numbers)->pluck('id')->all();
        foreach ($ids as $id) {
            IssueCodeLink::firstOrCreate($row((int) $id));
        }

        return $ids;
    }

    /** @param  list<int>  $issueIds */
    private function autoMove(Repository $repo, array $issueIds, string $option, string $origin): void
    {
        $stateId = $repo->option($option);
        $state = $stateId ? WorkflowState::where('project_id', $repo->project_id)->find($stateId) : null;
        if (! $state) {
            return;
        }
        foreach (Issue::with('project', 'status')->whereIn('id', $issueIds)->get() as $issue) {
            $this->issues->autoTransition($issue, $state, $origin);
        }
    }

    /** @param  list<array{login: string, state: string, at: string|null}>  $reviews */
    private function reviewState(array $reviews, string $state): string
    {
        // La última revisión de cada persona es la que vale.
        $last = [];
        foreach ($reviews as $r) {
            if (in_array($r['state'], ['APPROVED', 'CHANGES_REQUESTED', 'DISMISSED'], true)) {
                $last[$r['login']] = $r['state'];
            }
        }

        return match (true) {
            in_array('CHANGES_REQUESTED', $last, true) => 'cambios',
            in_array('APPROVED', $last, true) => 'aprobada',
            $state === 'abierto' => 'pendiente',
            default => 'sin_revision',
        };
    }
}

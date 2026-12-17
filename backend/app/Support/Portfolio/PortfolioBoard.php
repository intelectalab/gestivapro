<?php

namespace App\Support\Portfolio;

use App\Models\AiEvaluation;
use App\Models\AiFixRequest;
use App\Models\AiVerification;
use App\Models\AiVerificationItem;
use App\Models\Delivery;
use App\Models\Finding;
use App\Models\Issue;
use App\Models\Portfolio;
use App\Models\Project;
use App\Models\RepoCommit;
use App\Models\Repository;
use App\Models\User;
use App\Support\Ai\Providers;
use App\Support\Delivery\Standard;
use App\Support\Projects\ProjectAccess;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * S48 (CAR-01) · Filas de la cartera: una por proyecto visible, con cada dato solo si la persona tiene el permiso que lo ve en
 * su pantalla, ordenadas por riesgo (Estándar en rojo, más críticos, más días sin commits). S49: la usan la pantalla Cartera,
 * la ayuda con datos (AYU-02) y los avisos (CAR-02), así las tres dicen lo mismo con los mismos permisos.
 */
class PortfolioBoard
{
    public function __construct(private readonly ProjectAccess $projects, private readonly Standard $standard) {}

    /**
     * @return array{rows: Collection<int, array<string, mixed>>, portfolios: Collection<int, string>}
     */
    public function build(User $user): array
    {
        $projects = $this->projects->visibleQuery($user)->where('status', '!=', 'archivado')->orderBy('name')->get();
        $ids = $projects->pluck('id')->all() ?: [0];
        $links = DB::table('portfolio_projects')->whereIn('project_id', $ids)->get()->groupBy('project_id');
        $portfolios = Portfolio::orderBy('name')->get(['id', 'name']);
        $findings = Finding::whereIn('project_id', $ids)->whereIn('status', Finding::OPEN)->whereIn('severity', ['critica', 'alta'])
            ->selectRaw('project_id, severity, count(*) as n')->groupBy('project_id', 'severity')->get()->groupBy('project_id');
        $waiting = Delivery::whereIn('project_id', $ids)->where('state', 'aprobacion')->selectRaw('project_id, count(*) as n')->groupBy('project_id')->pluck('n', 'project_id');
        $ai = AiEvaluation::whereIn('project_id', $ids)->where('created_at', '>=', now()->startOfMonth())->selectRaw('project_id, coalesce(sum(input_tokens + output_tokens), 0) as t')->groupBy('project_id')->pluck('t', 'project_id');
        $repos = Repository::whereIn('project_id', $ids)->get(['id', 'project_id']);
        $lastCommit = RepoCommit::whereIn('repository_id', $repos->pluck('id')->all() ?: [0])->selectRaw('repository_id, max(committed_at) as at')->groupBy('repository_id')->pluck('at', 'repository_id');
        $stories = Issue::whereIn('project_id', $ids)->whereNotNull('kit_code')->where('kit_status', 'vigente')
            ->selectRaw('project_id, count(*) as n, sum(case when kit_needs_review then 1 else 0 end) as review')->groupBy('project_id')->get()->keyBy('project_id');
        $kitRuns = AiVerification::whereIn('project_id', $ids)->where('kind', 'kit')->where('status', 'terminado')->orderByDesc('id')->get(['id', 'project_id', 'scope', 'finished_at'])->unique('project_id')->keyBy('project_id');
        $kitDone = AiVerificationItem::whereIn('verification_id', $kitRuns->pluck('id')->all() ?: [0])
            ->selectRaw("verification_id, count(*) as n, sum(case when verdict = 'cumple' then 1 else 0 end) as done")->groupBy('verification_id')->get()->keyBy('verification_id');

        // S50 (COR-02): correcciones con IA propuestas (llegaron a PR) y fusionadas, por proyecto y por IA.
        $fixes = AiFixRequest::whereIn('project_id', $ids)->whereIn('status', ['pr_abierto', 'fusionada', 'cerrada'])
            ->selectRaw("project_id, ai_provider, count(*) as n, sum(case when status = 'fusionada' then 1 else 0 end) as merged")->groupBy('project_id', 'ai_provider')->get()->groupBy('project_id');

        $rows = $projects->map(function (Project $p) use ($user, $links, $portfolios, $findings, $waiting, $ai, $repos, $lastCommit, $stories, $kitRuns, $kitDone, $fixes) {
            $sec = $this->projects->can($user, $p, 'sec_view');
            $code = $this->projects->can($user, $p, 'code_view');
            $light = $sec && $p->apply_delivery_standard ? $this->standard->evaluate($p) : null;
            $own = collect($findings[$p->id] ?? []);
            $repoIds = $repos->where('project_id', $p->id)->pluck('id');
            $last = $repoIds->map(fn ($id) => $lastCommit[$id] ?? null)->filter()->max();
            $kit = $stories[$p->id] ?? null;
            $run = $kitRuns[$p->id] ?? null;
            $counts = $run ? ($kitDone[$run->id] ?? null) : null;

            return [
                'key' => $p->key, 'name' => $p->name, 'paused' => $p->status === 'pausado',
                'portfolios' => collect($links[$p->id] ?? [])->pluck('portfolio_id')->map(fn ($id) => $portfolios->firstWhere('id', $id)?->name)->filter()->values(),
                'standard' => $light ? ['light' => $light['light'], 'pass' => $light['pass_count'], 'total' => $light['total'], 'link' => "/proyectos/{$p->key}/entrega"] : null,
                'kit' => ! $code ? null : ($kit ? [
                    'stories' => (int) $kit->n, 'needs_review' => (int) $kit->review,
                    'pct' => $counts && $counts->n ? (int) round($counts->done * 100 / $counts->n) : null,
                    'at' => $run?->finished_at?->toIso8601String(), 'independent' => $run ? (bool) ($run->scope['independent'] ?? true) : null,
                    'link' => "/proyectos/{$p->key}/verificacion-ia?tab=kit", 'review_link' => "/proyectos/{$p->key}/lista",
                ] : ['stories' => 0]),
                'findings' => $sec ? ['critica' => (int) ($own->firstWhere('severity', 'critica')->n ?? 0), 'alta' => (int) ($own->firstWhere('severity', 'alta')->n ?? 0), 'link' => "/proyectos/{$p->key}/seguridad/hallazgos"] : null,
                'deliveries' => $code ? ['waiting' => (int) ($waiting[$p->id] ?? 0), 'link' => "/proyectos/{$p->key}/entregas"] : null,
                'fixes' => $sec ? [
                    'proposed' => (int) collect($fixes[$p->id] ?? [])->sum('n'), 'merged' => (int) collect($fixes[$p->id] ?? [])->sum('merged'),
                    'by_ai' => collect($fixes[$p->id] ?? [])->map(fn ($f) => ['label' => Providers::LIST[$f->ai_provider]['label'] ?? (string) $f->ai_provider, 'proposed' => (int) $f->n, 'merged' => (int) $f->merged])->values(),
                    'link' => "/proyectos/{$p->key}/seguridad/correcciones",
                ] : null,
                'ai' => $code ? ['tokens' => (int) ($ai[$p->id] ?? 0), 'cap' => $p->ai_monthly_tokens !== null ? (int) $p->ai_monthly_tokens : null] : null,
                'activity' => $code ? ($repoIds->isEmpty() ? ['repo' => false] : [
                    'repo' => true, 'last_commit' => $last ? Carbon::parse($last)->toIso8601String() : null,
                    'days' => $last ? (int) Carbon::parse($last)->startOfDay()->diffInDays(today()) : null, 'link' => "/proyectos/{$p->key}/codigo",
                ]) : null,
            ];
        });

        $rank = ['rojo' => 0, 'ambar' => 1, 'verde' => 2];
        $rows = $rows->sortBy(fn ($r) => [
            $rank[$r['standard']['light'] ?? ''] ?? 3,
            -($r['findings']['critica'] ?? 0),
            -($r['activity']['days'] ?? -1),
            $r['name'],
        ])->values();

        return ['rows' => $rows, 'portfolios' => $portfolios->filter(fn ($pf) => $links->flatten()->contains('portfolio_id', $pf->id))->pluck('name')->values()];
    }
}

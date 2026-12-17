<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AiEvaluation;
use App\Models\AiVerification;
use App\Models\AiVerificationItem;
use App\Models\Delivery;
use App\Models\Finding;
use App\Models\Issue;
use App\Models\Portfolio;
use App\Models\Project;
use App\Models\RepoCommit;
use App\Models\Repository;
use App\Support\Delivery\Standard;
use App\Support\Projects\ProjectAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * S48 (CAR-01) · Cartera: todos los proyectos que la persona puede ver, en una fila cada uno, ordenados por riesgo (Estándar
 * en rojo, más hallazgos críticos, más días sin commits). Junta el semáforo de entregas, el avance del kit, los hallazgos,
 * las entregas esperando aprobación, el consumo de IA del mes y la actividad del repositorio. Cada dato se muestra solo si
 * la persona tiene el permiso que lo ve en su pantalla, y cada cifra lleva a esa pantalla (RN-236).
 */
class PortfolioBoardController extends Controller
{
    public function __construct(private readonly ProjectAccess $projects, private readonly Standard $standard) {}

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $data = $request->validate(['limit' => ['nullable', 'integer', 'min:1', 'max:200']]);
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

        $rows = $projects->map(function (Project $p) use ($user, $links, $portfolios, $findings, $waiting, $ai, $repos, $lastCommit, $stories, $kitRuns, $kitDone) {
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
                'key' => $p->key, 'name' => $p->name,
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

        return response()->json(['data' => [
            'rows' => isset($data['limit']) ? $rows->take((int) $data['limit'])->values() : $rows,
            'total' => $rows->count(),
            'portfolios' => $portfolios->filter(fn ($pf) => $links->flatten()->contains('portfolio_id', $pf->id))->pluck('name')->values(),
        ]]);
    }
}

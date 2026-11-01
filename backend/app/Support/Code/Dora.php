<?php

namespace App\Support\Code;

use App\Models\Deployment;
use App\Models\Environment;
use App\Models\Project;
use App\Models\RepoCommit;
use App\Models\RepoPullRequest;
use App\Models\Repository;

/**
 * Métricas DORA de los últimos 30 días, con los datos registrados (no estimados):
 *  - frecuencia de despliegue: despliegues a Producción por día;
 *  - tiempo de cambio: del commit a Producción (mediana, en horas);
 *  - fallos de cambio: % de despliegues a Producción marcados como fallidos o revertidos;
 *  - PR grandes sin revisión: de los PR fusionados con más líneas que el umbral, % sin aprobación.
 * Sin datos, el valor es null y la pantalla dice «Sin datos todavía».
 */
class Dora
{
    public const DAYS = 30;

    /** @return array{deploy_frequency: float|null, lead_time_hours: float|null, change_failure_pct: int|null, large_unreviewed_pct: int|null, large_pr_lines: int, prod_deployments: int, large_prs: int} */
    public function metrics(Project $project, ?Repository $repo): array
    {
        $from = now()->subDays(self::DAYS);
        $prodIds = Environment::where('project_id', $project->id)->where('kind', 'produccion')->pluck('id');
        $deploys = Deployment::whereIn('environment_id', $prodIds)->where('deployed_at', '>=', $from)->get(['id', 'status', 'commit_sha', 'deployed_at']);

        $leadTimes = [];
        if ($repo) {
            $shas = $deploys->pluck('commit_sha')->filter()->unique()->all();
            $commits = RepoCommit::where('repository_id', $repo->id)->whereIn('sha', $shas)->pluck('committed_at', 'sha');
            foreach ($deploys as $d) {
                if ($d->commit_sha && isset($commits[$d->commit_sha])) {
                    $leadTimes[] = max(0, $commits[$d->commit_sha]->diffInMinutes($d->deployed_at)) / 60;
                }
            }
        }

        $threshold = $repo?->large_pr_lines ?? 400;
        $large = $repo
            ? RepoPullRequest::where('repository_id', $repo->id)->where('state', 'fusionado')->where('merged_at', '>=', $from)->whereRaw('additions + deletions > ?', [$threshold])->get(['review_state'])
            : collect();

        return [
            'deploy_frequency' => $deploys->isEmpty() ? null : round($deploys->count() / self::DAYS, 1),
            'lead_time_hours' => $leadTimes === [] ? null : round($this->median($leadTimes), 1),
            'change_failure_pct' => $deploys->isEmpty() ? null : (int) round(100 * $deploys->whereIn('status', ['fallido', 'revertido'])->count() / $deploys->count()),
            'large_unreviewed_pct' => $large->isEmpty() ? null : (int) round(100 * $large->where('review_state', '!=', 'aprobada')->count() / $large->count()),
            'large_pr_lines' => $threshold,
            'prod_deployments' => $deploys->count(),
            'large_prs' => $large->count(),
        ];
    }

    /** @param  list<float>  $values */
    private function median(array $values): float
    {
        sort($values);
        $n = count($values);

        return $n % 2 ? $values[intdiv($n, 2)] : ($values[$n / 2 - 1] + $values[$n / 2]) / 2;
    }
}

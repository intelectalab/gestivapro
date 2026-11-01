<?php

namespace App\Support\Ai;

use App\Models\Finding;
use App\Models\Project;
use App\Models\RepoCommit;
use App\Models\RepoPullRequest;
use App\Models\Repository;
use Illuminate\Support\Carbon;

/**
 * Índice de riesgo del código hecho con IA (S12-3), de 0 (sin señales) a 100, por repositorio:
 *  - PR grandes sin revisión (35 %): % de PR fusionados de más de N líneas sin aprobación de otra persona;
 *  - dependencias sospechosas (25 %): hallazgos abiertos del motor «dependencias» (25 puntos cada uno, tope 100);
 *  - commits con coautor IA (20 %): % de commits con «Co-Authored-By» de una herramienta de IA (×2, tope 100);
 *  - hallazgos por cada 1 000 líneas (20 %): hallazgos nuevos sobre las líneas agregadas en PR fusionados (×20, tope 100).
 * Nivel: bajo < 30, medio 30–59, alto ≥ 60.
 */
class AiRisk
{
    public const WEIGHTS = ['large_prs' => 35, 'deps' => 25, 'ai_commits' => 20, 'findings' => 20];

    public const HIGH = 60;

    /** Herramientas de IA que firman como coautor. */
    private const AI_COAUTHORS = '/co-authored-by:[^\n]*(claude|anthropic|copilot|cursor|codeium|windsurf|tabnine|gemini|chatgpt|openai|devin|aider|amazon q|codewhisperer|jules|codex)/i';

    /** @return array<string, mixed> */
    public function evaluate(Project $project, Repository $repo, int $days): array
    {
        $to = now();
        $from = $to->copy()->subDays($days);
        $current = $this->window($project, $repo, $from, $to);

        $trend = [];
        for ($i = 5; $i >= 0; $i--) {
            $start = now()->startOfMonth()->subMonths($i);
            $end = $i === 0 ? now() : $start->copy()->endOfMonth();
            $w = $this->window($project, $repo, $start, $end);
            $trend[] = ['month' => $start->toDateString(), 'score' => $w['score']];
        }

        return $current + ['days' => $days, 'repository' => $repo->owner.'/'.$repo->name, 'trend' => $trend, 'suggestion' => $this->suggestion($current)];
    }

    /** @return array{score: int|null, level: string|null, components: array<string, array<string, mixed>>} */
    public function window(Project $project, Repository $repo, Carbon $from, Carbon $to): array
    {
        $threshold = $repo->large_pr_lines ?: 400;
        $merged = RepoPullRequest::where('repository_id', $repo->id)->where('state', 'fusionado')->whereBetween('merged_at', [$from, $to])->get(['additions', 'deletions', 'review_state']);
        $large = $merged->filter(fn ($pr) => $pr->additions + $pr->deletions > $threshold);
        $unreviewed = $large->where('review_state', '!=', 'aprobada')->count();
        $largePct = $large->isEmpty() ? 0 : (int) round(100 * $unreviewed / $large->count());

        $commits = RepoCommit::where('repository_id', $repo->id)->whereBetween('committed_at', [$from, $to])->pluck('message');
        $aiCommits = $commits->filter(fn ($m) => preg_match(self::AI_COAUTHORS, (string) $m) === 1)->count();
        $aiPct = $commits->isEmpty() ? 0 : (int) round(100 * $aiCommits / $commits->count());

        $deps = Finding::where('project_id', $project->id)->where('engine', 'dependencias')->where('first_seen_at', '<=', $to)
            ->where(fn ($q) => $q->whereNull('closed_at')->orWhere('closed_at', '>=', $from))->count();

        $lines = (int) $merged->sum('additions');
        $newFindings = Finding::where('project_id', $project->id)->whereBetween('first_seen_at', [$from, $to])->count();
        $rate = $lines > 0 ? round($newFindings / ($lines / 1000), 1) : 0.0;

        $scores = [
            'large_prs' => $largePct,
            'deps' => min(100, $deps * 25),
            'ai_commits' => min(100, $aiPct * 2),
            'findings' => (int) min(100, round($rate * 20)),
        ];
        $hasData = $merged->isNotEmpty() || $commits->isNotEmpty() || $deps > 0;
        $score = $hasData ? (int) round(array_sum(array_map(fn ($k) => $scores[$k] * self::WEIGHTS[$k] / 100, array_keys(self::WEIGHTS)))) : null;

        return [
            'score' => $score,
            'level' => $score === null ? null : ($score >= self::HIGH ? 'alto' : ($score >= 30 ? 'medio' : 'bajo')),
            'components' => [
                'large_prs' => ['value' => $unreviewed, 'of' => $large->count(), 'pct' => $largePct, 'score' => $scores['large_prs'], 'threshold' => $threshold],
                'ai_commits' => ['value' => $aiCommits, 'of' => $commits->count(), 'pct' => $aiPct, 'score' => $scores['ai_commits']],
                'deps' => ['value' => $deps, 'score' => $scores['deps']],
                'findings' => ['value' => $rate, 'new' => $newFindings, 'lines' => $lines, 'score' => $scores['findings']],
            ],
        ];
    }

    /** @param  array<string, mixed>  $w */
    private function suggestion(array $w): ?string
    {
        if ($w['score'] === null || $w['score'] === 0) {
            return null;
        }
        $top = collect(self::WEIGHTS)->map(fn ($weight, $k) => $w['components'][$k]['score'] * $weight)->sortDesc()->keys()->first();

        return match ($top) {
            'large_prs' => 'Exigir revisión de otra persona en los PR de más de '.$w['components']['large_prs']['threshold'].' líneas reduce el componente que más pesa.',
            'deps' => 'Revisa las dependencias sospechosas: confirma que el paquete es el correcto antes de usarlo.',
            'ai_commits' => 'Muchos commits vienen de una herramienta de IA: pide revisión humana de esos cambios.',
            default => 'Aparecen muchos hallazgos nuevos por línea agregada: escanea en cada PR para verlos antes de fusionar.',
        };
    }
}

<?php

namespace App\Console\Commands;

use App\Models\Organization;
use App\Models\Project;
use App\Models\Repository;
use App\Support\Ai\AiRisk;
use App\Support\Ai\SuspiciousDeps;
use App\Support\Notify\Notifier;
use App\Support\Tenancy\OrgContext;
use Illuminate\Console\Command;
use Throwable;

/**
 * Revisión diaria de S12: dependencias sospechosas del inventario y aviso al líder cuando el
 * índice de riesgo IA de un repositorio llega a «alto» (una vez por mes y repositorio).
 */
class AiWatchCommand extends Command
{
    protected $signature = 'tfa:ai-watch';

    protected $description = 'Busca dependencias sospechosas y avisa del riesgo alto de código hecho con IA';

    public function handle(OrgContext $context, AiRisk $risk, Notifier $notifier): int
    {
        foreach ($context->runAsSystem(fn () => Organization::where('status', 'activa')->pluck('id')) as $orgId) {
            try {
                $context->runForOrg($orgId, function () use ($orgId, $risk, $notifier) {
                    $d = app(SuspiciousDeps::class)->run();
                    $alerts = 0;
                    foreach (Repository::with('project')->get() as $repo) {
                        $project = $repo->project;
                        if (! $project instanceof Project || $project->isArchived()) {
                            continue;
                        }
                        $w = $risk->window($project, $repo, now()->subDays(30), now());
                        if (($w['score'] ?? 0) >= AiRisk::HIGH) {
                            $alerts += $notifier->send($notifier->projectLeads($project), 'ai_risk_high', "Riesgo alto de código hecho con IA en {$repo->owner}/{$repo->name}: índice {$w['score']}", "/proyectos/{$project->key}/riesgo-ia", $project, false, "ai-risk:{$repo->id}:".now()->format('Y-m'));
                        }
                    }
                    $this->line("Organización {$orgId}: {$d['checked']} componentes revisados, {$d['opened']} sospechosos nuevos, {$d['closed']} cerrados, {$alerts} avisos de riesgo alto.");
                });
            } catch (Throwable $e) {
                report($e);
                $this->error("Organización {$orgId}: la revisión falló.");
            }
        }

        return self::SUCCESS;
    }
}

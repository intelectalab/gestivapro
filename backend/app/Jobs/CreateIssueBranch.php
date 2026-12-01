<?php

namespace App\Jobs;

use App\Models\Issue;
use App\Models\Repository;
use App\Models\WorkflowState;
use App\Support\Code\GitHubClient;
use App\Support\Code\GitHubException;
use App\Support\Projects\Activities;
use App\Support\Tenancy\OrgContext;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Str;

/**
 * Automatismo «Crear rama al mover a En progreso»: crea en GitHub la rama «pcl-87-titulo».
 * Va en la cola, para no demorar el tablero si GitHub tarda. Si GitHub falla por algo pasajero se reintenta
 * a 1 y a 5 minutos (D-38-2); si no, queda anotado en la actividad de la incidencia.
 */
class CreateIssueBranch implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public function __construct(public string $orgId, public int $issueId) {}

    public static function dispatchIfEnabled(Issue $issue, WorkflowState $to): void
    {
        $repo = Repository::where('project_id', $issue->project_id)->first();
        if ($repo && $repo->hasToken() && $repo->token_can_write && $repo->option('branch_state_id') === $to->id) {
            self::dispatch($issue->org_id, $issue->id)->afterCommit();
        }
    }

    public static function branchName(Issue $issue): string
    {
        return Str::lower($issue->key()).'-'.Str::limit(Str::slug($issue->title), 40, '');
    }

    public function handle(OrgContext $context): void
    {
        $context->runForOrg($this->orgId, function (): void {
            $issue = Issue::with('project')->find($this->issueId);
            $repo = $issue ? Repository::where('project_id', $issue->project_id)->first() : null;
            if (! $issue || ! $repo || ! $repo->hasToken()) {
                return;
            }

            $branch = self::branchName($issue);
            try {
                $created = (new GitHubClient((string) $repo->token_encrypted, $repo->owner, $repo->name))->createBranch($branch, $repo->default_branch);
                Activities::log($issue->project, $issue, 'code.branch', $created ? "Creó la rama {$branch} en GitHub" : "La rama {$branch} ya existía en GitHub");
            } catch (GitHubException $e) {
                $attempt = $this->attempts();
                if ($e->isTemporary() && $attempt < $this->tries) {
                    $this->release(60 * SyncRepository::RETRY_MINUTES[$attempt - 1]);

                    return;
                }
                Activities::log($issue->project, $issue, 'code.branch_error', "No se pudo crear la rama {$branch}: {$e->getMessage()}");
            }
        });
    }
}

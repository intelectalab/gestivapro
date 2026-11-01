<?php

namespace App\Console\Commands;

use App\Models\Repository;
use App\Support\Code\GitHubException;
use App\Support\Code\RepoSync;
use App\Support\Tenancy\OrgContext;
use Illuminate\Console\Command;

/** Lee lo nuevo de GitHub de cada repositorio conectado. El programador lo corre cada 5 minutos. */
class SyncRepositories extends Command
{
    protected $signature = 'tfa:sync-repos {--force : Sincroniza aunque se haya leído hace menos de 4 minutos}';

    protected $description = 'Sincroniza con GitHub los repositorios de los proyectos';

    public function handle(OrgContext $context, RepoSync $sync): int
    {
        $repos = $context->runAsSystem(fn () => Repository::where('sync_enabled', true)->whereNotNull('token_encrypted')
            ->when(! $this->option('force'), fn ($q) => $q->where(fn ($w) => $w->whereNull('last_synced_at')->orWhere('last_synced_at', '<', now()->subMinutes(4))))
            ->get(['id', 'org_id']));

        foreach ($repos as $row) {
            $context->runForOrg($row->org_id, function () use ($row, $sync): void {
                $repo = Repository::with('project')->find($row->id);
                if (! $repo || $repo->project === null || $repo->project->isArchived()) {
                    return;
                }
                try {
                    $s = $sync->sync($repo);
                    $this->line("{$repo->fullName()}: {$s['commits']} commits, {$s['pull_requests']} PR, {$s['runs']} ejecuciones, {$s['releases']} releases, {$s['deployments']} despliegues.");
                } catch (GitHubException $e) {
                    $this->warn("{$repo->fullName()}: {$e->getMessage()}");
                }
            });
        }
        $this->info("Repositorios revisados: {$repos->count()}.");

        return self::SUCCESS;
    }
}

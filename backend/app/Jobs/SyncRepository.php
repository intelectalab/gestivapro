<?php

namespace App\Jobs;

use App\Models\Repository;
use App\Support\Code\GitHubException;
use App\Support\Code\RepoSync;
use App\Support\Tenancy\OrgContext;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * D-38-2 · Sincroniza un repositorio en la cola: lo usan el aviso entrante de GitHub (que así responde al
 * instante) y «Sincronizar ahora» cuando GitHub falló por algo pasajero. Si el error es pasajero (sin conexión,
 * límite de consultas, GitHub caído) se reintenta a 1 y a 5 minutos; si no, queda en «último error» del
 * repositorio. Uno por repositorio a la vez: una ráfaga de avisos no apila sincronizaciones.
 */
class SyncRepository implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    /** Minutos de espera antes del segundo y del tercer intento. */
    public const RETRY_MINUTES = [1, 5];

    public int $tries = 3;

    /** Menos que el retry_after de la cola (90 s), para que nunca la tomen dos veces a la vez. */
    public int $timeout = 85;

    public int $uniqueFor = 900;

    public function __construct(public string $orgId, public int $repositoryId) {}

    public function uniqueId(): string
    {
        return (string) $this->repositoryId;
    }

    public function handle(OrgContext $context, RepoSync $sync): void
    {
        $context->runForOrg($this->orgId, function () use ($sync): void {
            $repo = Repository::find($this->repositoryId);
            if (! $repo || ! $repo->hasToken()) {
                return;
            }
            try {
                $sync->sync($repo);
            } catch (GitHubException $e) {
                // RepoSync ya dejó el mensaje en last_sync_error.
                $attempt = $this->attempts();
                if ($e->isTemporary() && $attempt < $this->tries) {
                    $this->release(60 * self::RETRY_MINUTES[$attempt - 1]);
                }
            }
        });
    }
}

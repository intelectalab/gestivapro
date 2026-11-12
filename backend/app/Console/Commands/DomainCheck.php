<?php

namespace App\Console\Commands;

use App\Models\SecAsset;
use App\Support\Notify\Notifier;
use App\Support\Security\DomainVerifier;
use App\Support\Tenancy\OrgContext;
use Illuminate\Console\Command;

/**
 * S26 (SEC-16): cada día vuelve a revisar los dominios verificados hace más de 30 días y avisa al líder
 * si falla. También avisa 7 días antes de que termine la gracia de un sitio sin verificar.
 */
class DomainCheck extends Command
{
    protected $signature = 'tfa:domain-check';

    protected $description = 'Vuelve a verificar los dominios de los sitios y API cada 30 días';

    public function handle(OrgContext $context, DomainVerifier $verifier, Notifier $notifier): int
    {
        $assets = $context->runAsSystem(fn () => SecAsset::with('project')->whereIn('kind', SecAsset::NEEDS_LETTER)->where('active', true)->get());
        $failed = 0;
        foreach ($assets as $asset) {
            $context->runForOrg($asset->org_id, function () use ($asset, $verifier, $notifier, &$failed): void {
                $link = "/proyectos/{$asset->project->key}/seguridad/activos";
                if ($asset->domain_verified_at && (! $asset->domain_checked_at || $asset->domain_checked_at->lt(now()->subDays(DomainVerifier::RECHECK_DAYS)))) {
                    if (! $verifier->check($asset)['ok']) {
                        $failed++;
                        $notifier->send($notifier->projectLeads($asset->project), 'domain_check', "Falló la verificación del dominio de {$asset->name}: ZAP queda bloqueado hasta verificar de nuevo", $link, $asset->project, true, "domain:{$asset->id}:".today()->toDateString());
                    }
                } elseif (! $asset->domain_verified_at && $asset->domain_grace_until && today()->diffInDays($asset->domain_grace_until, false) === 7) {
                    $notifier->send($notifier->projectLeads($asset->project), 'domain_check', "En 7 días ZAP se bloquea para {$asset->name} si no verificas su dominio", $link, $asset->project, true, "domain-grace:{$asset->id}");
                }
            });
        }
        $this->info("Dominios revisados: {$assets->count()} · fallaron: {$failed}");

        return self::SUCCESS;
    }
}

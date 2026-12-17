<?php

namespace App\Console\Commands;

use App\Models\Organization;
use App\Support\Portfolio\PortfolioAlerts;
use App\Support\Tenancy\OrgContext;
use Illuminate\Console\Command;

/** S49 (CAR-02) · Cada hora: avisos de la cartera (proyecto detenido, kit que baja, crítico nuevo, fusión sin aprobación). */
class PortfolioAlertsCheck extends Command
{
    protected $signature = 'tfa:cartera-avisos';

    protected $description = 'Avisa cuando un proyecto de la cartera se detiene o empeora';

    public function handle(OrgContext $context, PortfolioAlerts $alerts): int
    {
        $total = 0;
        foreach ($context->runAsSystem(fn () => Organization::where('status', 'activa')->pluck('id')) as $orgId) {
            $total += $context->runForOrg($orgId, fn () => $alerts->check($orgId));
        }
        $this->line("Avisos de la cartera: {$total}.");

        return self::SUCCESS;
    }
}

<?php

namespace App\Console\Commands;

use App\Models\Organization;
use App\Support\Portfolio\PortfolioAlerts;
use App\Support\Tenancy\OrgContext;
use Illuminate\Console\Command;

/** S49 (CAR-02) · Lunes 08:00 (Lima): resumen semanal de la cartera por correo a los administradores que no lo apagaron. */
class PortfolioWeekly extends Command
{
    protected $signature = 'tfa:cartera-semanal';

    protected $description = 'Envía el resumen semanal de la cartera por correo';

    public function handle(OrgContext $context, PortfolioAlerts $alerts): int
    {
        $total = 0;
        foreach ($context->runAsSystem(fn () => Organization::where('status', 'activa')->pluck('id')) as $orgId) {
            $total += $context->runForOrg($orgId, fn () => $alerts->weekly($orgId));
        }
        $this->line("Resúmenes de la cartera enviados: {$total}.");

        return self::SUCCESS;
    }
}

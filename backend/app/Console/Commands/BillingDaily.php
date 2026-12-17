<?php

namespace App\Console\Commands;

use App\Models\Organization;
use App\Support\Billing\Billing;
use App\Support\Billing\OrgPurge;
use App\Support\Ops\PlatformMode;
use App\Support\Tenancy\OrgContext;
use Illuminate\Console\Command;
use Throwable;

/**
 * S14 · Cada día a las 6:30: avisos de la prueba, pagos atrasados, paso a solo lectura, avisos del 80 %
 * de los límites y borrado de las organizaciones que llegaron a su fecha (sin pago o cerradas).
 */
class BillingDaily extends Command
{
    protected $signature = 'tfa:billing-daily {--sin-borrar : revisa todo pero no borra ninguna organización}';

    protected $description = 'Prueba gratuita, cobros atrasados, solo lectura y borrado de cuentas';

    public function handle(Billing $billing, OrgPurge $purge, OrgContext $context): int
    {
        if (PlatformMode::isInternal()) {
            $this->line('Modo interno: no se cobra nada (S46, OPI-01). Cambia el modo en Plataforma › General para volver a cobrar.');

            return self::SUCCESS;
        }
        $out = $billing->daily();
        $this->line("Avisos de prueba: {$out['trial_warned']} · pruebas vencidas: {$out['expired']} · pagos atrasados: {$out['past_due']} · a solo lectura: {$out['read_only']} · avisos de borrado: {$out['delete_warned']}.");

        foreach ($out['to_delete'] as $orgId) {
            $org = $context->runAsSystem(fn () => Organization::find($orgId));
            if (! $org || $this->option('sin-borrar')) {
                $this->line('Por borrar: '.($org?->name ?? $orgId));

                continue;
            }
            try {
                $purge->purge($org);
                $this->line("Borrada: {$org->name}.");
            } catch (Throwable $e) {
                report($e);
                $this->error("No se pudo borrar {$org->name}: {$e->getMessage()}");
            }
        }

        return self::SUCCESS;
    }
}

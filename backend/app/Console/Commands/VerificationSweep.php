<?php

namespace App\Console\Commands;

use App\Models\Organization;
use App\Support\Ai\Verification;
use App\Support\Tenancy\OrgContext;
use Illuminate\Console\Command;

/** S37: cierra las verificaciones con IA sin avance por más de 2 horas o en cola sin runner por más de 24 (cada 30 minutos). */
class VerificationSweep extends Command
{
    protected $signature = 'tfa:verificaciones-barrido';

    protected $description = 'Cierra las verificaciones con IA que quedaron sin avance';

    public function handle(OrgContext $context): int
    {
        $total = 0;
        foreach ($context->runAsSystem(fn () => Organization::pluck('id')) as $orgId) {
            $total += $context->runForOrg($orgId, fn () => Verification::sweep());
        }
        $this->line("Verificaciones cerradas por falta de avance: {$total}.");

        return self::SUCCESS;
    }
}

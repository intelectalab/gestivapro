<?php

namespace App\Console\Commands;

use App\Models\Organization;
use App\Support\Notify\Notifier;
use App\Support\Tenancy\OrgContext;
use Illuminate\Console\Command;

/** Resumen diario por correo (8:00) de los avisos no urgentes de cada persona (S5-10). */
class NoticesDigest extends Command
{
    protected $signature = 'tfa:notices-digest';

    protected $description = 'Envía por correo el resumen diario de avisos';

    public function handle(OrgContext $context, Notifier $notifier): int
    {
        $total = 0;
        foreach ($context->runAsSystem(fn () => Organization::where('status', 'activa')->pluck('id')) as $orgId) {
            $total += $context->runForOrg($orgId, fn () => $notifier->digest($orgId));
        }
        $this->line("Resúmenes enviados: {$total}.");

        return self::SUCCESS;
    }
}

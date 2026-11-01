<?php

namespace App\Console\Commands;

use App\Models\Organization;
use App\Support\Tenancy\OrgContext;
use App\Support\Trash\Trash;
use Illuminate\Console\Command;

/** Borra para siempre lo que lleva más de 30 días en la papelera (cada día a las 3:30). */
class TrashPurge extends Command
{
    protected $signature = 'tfa:trash-purge';

    protected $description = 'Borra lo que lleva más de 30 días en la papelera';

    public function handle(OrgContext $context, Trash $trash): int
    {
        $total = 0;
        foreach ($context->runAsSystem(fn () => Organization::pluck('id')) as $orgId) {
            $total += $context->runForOrg($orgId, fn () => $trash->purge(now()->subDays(Trash::DAYS)));
        }
        $this->line("Borrados para siempre: {$total}.");

        return self::SUCCESS;
    }
}

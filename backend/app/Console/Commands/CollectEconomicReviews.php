<?php

namespace App\Console\Commands;

use App\Models\AiVerificationPart;
use App\Support\Ai\Verification;
use App\Support\Tenancy\OrgContext;
use Illuminate\Console\Command;

/** D-GRA-3: recoge las respuestas del modo económico y borra los lotes del proveedor (cada 5 minutos). */
class CollectEconomicReviews extends Command
{
    protected $signature = 'tfa:ia-economica';

    protected $description = 'Recoge las revisiones con IA en modo económico que ya respondió el proveedor';

    public function handle(OrgContext $context): int
    {
        $total = 0;
        $orgs = $context->runAsSystem(fn () => AiVerificationPart::whereNotNull('batch_id')->where('batch_deleted', false)->distinct()->pluck('org_id'));
        foreach ($orgs as $orgId) {
            $total += $context->runForOrg($orgId, fn () => app(Verification::class)->collectEconomic());
        }
        $this->line("Partes recogidas: {$total}.");

        return self::SUCCESS;
    }
}

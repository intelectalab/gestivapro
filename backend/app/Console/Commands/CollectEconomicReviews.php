<?php

namespace App\Console\Commands;

use App\Models\AiVerification;
use App\Models\AiVerificationPart;
use App\Support\Ai\RunControl;
use App\Support\Ai\Verification;
use App\Support\Tenancy\OrgContext;
use Illuminate\Console\Command;

/** D-GRA-3: recoge las respuestas del modo económico y borra los lotes del proveedor y manda las partes que esperan turno (cada minuto). */
class CollectEconomicReviews extends Command
{
    protected $signature = 'tfa:ia-economica';

    protected $description = 'Recoge las revisiones con IA en modo económico que ya respondió el proveedor';

    public function handle(OrgContext $context): int
    {
        $total = 0;
        $sent = 0;
        $orgs = $context->runAsSystem(fn () => AiVerificationPart::where(fn ($q) => $q->whereNotNull('batch_id')->where('batch_deleted', false))->orWhere('status', 'en_espera')->distinct()->pluck('org_id'));
        foreach ($orgs as $orgId) {
            $context->runForOrg($orgId, function () use (&$total, &$sent): void {
                $total += app(Verification::class)->collectEconomic();
                foreach (AiVerification::whereIn('id', AiVerificationPart::where('status', 'en_espera')->select('verification_id'))->get() as $run) {
                    $sent += app(RunControl::class)->releaseWaiting($run);
                }
            });
        }
        $this->line("Partes recogidas: {$total}. Puestas en camino: {$sent}.");

        return self::SUCCESS;
    }
}

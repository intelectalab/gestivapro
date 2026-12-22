<?php

namespace App\Jobs;

use App\Models\AiVerificationItem;
use App\Support\Ai\Verification;
use App\Support\Tenancy\OrgContext;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;

/** S37 (B): verifica una incidencia terminada con la IA (una consulta). Cola «ia»: puede tardar más que un pedido web. */
class VerifyIssueProgress implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public int $timeout = 360;

    public int $tries = 1;

    public function __construct(public string $orgId, public int $itemId) {}

    public function handle(OrgContext $context, Verification $verification): void
    {
        $context->runForOrg($this->orgId, function () use ($verification): void {
            $item = AiVerificationItem::with('verification.project')->find($this->itemId);
            if ($item) {
                // Al pausar y reanudar pueden quedar dos trabajos de la misma incidencia: solo uno la revisa.
                Cache::lock("ia-item:{$this->itemId}", 600)->get(fn () => $verification->verifyIssue($item));
            }
        });
    }

    /** Murió sin terminar: la incidencia queda «No se pudo revisar» y la corrida sigue. */
    public function failed(): void
    {
        app(OrgContext::class)->runForOrg($this->orgId, function (): void {
            $item = AiVerificationItem::find($this->itemId);
            if ($item && $item->verdict === 'pendiente') {
                $item->forceFill(['verdict' => 'error', 'note' => 'La revisión tardó demasiado o falló.'])->save();
                app(Verification::class)->jobFailed($item->verification_id, 'Una incidencia no se pudo revisar.');
            }
        });
    }
}

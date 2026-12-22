<?php

namespace App\Jobs;

use App\Models\AiVerificationItem;
use App\Support\Ai\Verification;
use App\Support\Kits\KitProgress;
use App\Support\Tenancy\OrgContext;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;

/** S47 (KIT-04): evalúa una historia del kit con la IA (una consulta por IA). Cola «ia». */
class VerifyKitStory implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public int $timeout = 360;

    public int $tries = 1;

    /** @param  list<array{path: string, content: string, source: string}>|null  $files  null = commits y PR vinculados */
    public function __construct(public string $orgId, public int $itemId, public ?array $files) {}

    public function handle(OrgContext $context, KitProgress $kit): void
    {
        $context->runForOrg($this->orgId, function () use ($kit): void {
            $item = AiVerificationItem::with('verification.project')->find($this->itemId);
            if ($item) {
                // Al pausar y reanudar pueden quedar dos trabajos de la misma historia: solo uno la revisa.
                Cache::lock("ia-item:{$this->itemId}", 600)->get(fn () => $kit->verifyStory($item, $this->files));
            }
        });
    }

    /** Murió sin terminar: la historia queda «No se pudo revisar» y la corrida sigue. */
    public function failed(): void
    {
        $this->files = null;
        app(OrgContext::class)->runForOrg($this->orgId, function (): void {
            $item = AiVerificationItem::find($this->itemId);
            if ($item && $item->verdict === 'pendiente') {
                $item->forceFill(['verdict' => 'error', 'note' => 'La revisión tardó demasiado o falló.'])->save();
                app(Verification::class)->jobFailed($item->verification_id, 'Una historia no se pudo revisar.');
            }
        });
    }
}

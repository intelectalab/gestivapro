<?php

namespace App\Jobs;

use App\Models\AiVerification;
use App\Support\Ai\Verification;
use App\Support\Tenancy\OrgContext;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * S37 (A): revisa una parte del repositorio con la IA. El contenido ya viene limpio de claves y datos personales y se
 * borra de la cola al terminar (no se guarda el código).
 */
class ReviewCodePart implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public int $timeout = 540;

    public int $tries = 1;

    /** @param  list<array{path: string, content: string}>  $files */
    public function __construct(public string $orgId, public int $verificationId, public int $index, public array $files) {}

    public function handle(OrgContext $context, Verification $verification): void
    {
        $context->runForOrg($this->orgId, function () use ($verification): void {
            $model = AiVerification::with('project')->find($this->verificationId);
            if ($model) {
                $verification->reviewPart($model, $this->index, $this->files);
            }
        });
    }

    /** Murió sin terminar (tiempo máximo o error grave): la parte cuenta como hecha con error y se olvida el código. */
    public function failed(): void
    {
        $this->files = [];
        app(OrgContext::class)->runForOrg($this->orgId, fn () => app(Verification::class)->jobFailed($this->verificationId, "Parte {$this->index}: la revisión tardó demasiado o falló.", $this->index));
    }
}

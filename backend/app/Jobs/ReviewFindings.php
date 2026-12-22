<?php

namespace App\Jobs;

use App\Models\AiVerification;
use App\Support\Ai\Verification;
use App\Support\Tenancy\OrgContext;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** S38-2: la IA revisa un grupo de hallazgos reales (con su fragmento) y, si se pidió, el segundo revisor opina. */
class ReviewFindings implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public int $timeout = 360;

    public int $tries = 1;

    /** @param  list<int>  $findingIds */
    public function __construct(public string $orgId, public int $verificationId, public int $index, public array $findingIds) {}

    public function handle(OrgContext $context, Verification $verification): void
    {
        $context->runForOrg($this->orgId, function () use ($verification): void {
            $model = AiVerification::with('project')->find($this->verificationId);
            if ($model) {
                $verification->reviewFindings($model, $this->index, $this->findingIds);
            }
        });
    }

    public function failed(): void
    {
        app(OrgContext::class)->runForOrg($this->orgId, fn () => app(Verification::class)->jobFailed($this->verificationId, "Grupo {$this->index}: la revisión tardó demasiado o falló.", $this->index));
    }
}

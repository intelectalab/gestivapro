<?php

namespace App\Jobs;

use App\Models\Delivery;
use App\Support\Ai\Supervisor;
use App\Support\Tenancy\OrgContext;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** S42-3: las otras IA revisan el pull request en segundo plano, después de la IA principal del supervisor. */
class CrossReviewDelivery implements ShouldBeEncrypted, ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $timeout = 400;

    public int $tries = 1;

    public function __construct(public string $orgId, public int $deliveryId, public int $evaluationId) {}

    public function uniqueId(): string
    {
        return "cruzada-{$this->evaluationId}";
    }

    public function handle(OrgContext $context, Supervisor $supervisor): void
    {
        $context->runForOrg($this->orgId, function () use ($supervisor): void {
            $delivery = Delivery::with('project')->find($this->deliveryId);
            if ($delivery) {
                $supervisor->crossReview($delivery, $this->evaluationId);
            }
        });
    }
}

<?php

namespace App\Jobs;

use App\Models\AiFixRequest;
use App\Support\Ai\AiFixes;
use App\Support\Tenancy\OrgContext;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** S50 (COR-01): pide a la IA la corrección, la valida y abre el pull request. Cola «ia». */
class ProposeAiFix implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public int $timeout = 360;

    public int $tries = 1;

    public function __construct(public string $orgId, public int $fixId) {}

    public function handle(OrgContext $context, AiFixes $fixes): void
    {
        $context->runForOrg($this->orgId, function () use ($fixes): void {
            if ($fix = AiFixRequest::with('project')->find($this->fixId)) {
                $fixes->run($fix);
            }
        });
    }

    /** Murió sin terminar: queda «Fallida» con el motivo, y se puede pedir otra. */
    public function failed(): void
    {
        app(OrgContext::class)->runForOrg($this->orgId, function (): void {
            AiFixRequest::whereKey($this->fixId)->where('status', 'pedida')->update(['status' => 'fallida', 'error' => 'La corrección tardó demasiado o falló.']);
        });
    }
}

<?php

namespace App\Jobs;

use App\Models\ScanJob;
use App\Support\Security\ScanIngest;
use App\Support\Tenancy\OrgContext;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Lee los resultados de un escaneo después de responder (el CI no espera el proceso). */
class ProcessScan implements ShouldQueue
{
    use Queueable;

    public function __construct(public string $orgId, public int $jobId) {}

    public function handle(OrgContext $context, ScanIngest $ingest): void
    {
        $context->runForOrg($this->orgId, function () use ($ingest): void {
            $job = ScanJob::find($this->jobId);
            if ($job && $job->status === 'procesando') {
                $ingest->process($job);
            }
        });
    }
}

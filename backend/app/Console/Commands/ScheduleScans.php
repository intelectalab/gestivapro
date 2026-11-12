<?php

namespace App\Console\Commands;

use App\Models\ScanProfile;
use App\Support\Security\Scanning;
use App\Support\Tenancy\OrgContext;
use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;

/**
 * Cada 5 minutos: borra los archivos originales de más de 180 días, pone en cola (una sola vez en su hora) los escaneos diarios y semanales que tocan a esta hora y corta los
 * trabajos que pasaron su tiempo máximo.
 */
class ScheduleScans extends Command
{
    protected $signature = 'tfa:scan-schedule';

    protected $description = 'Pone en cola los escaneos programados y corta los que se pasaron de tiempo';

    public function handle(OrgContext $context, Scanning $scanning): int
    {
        $expired = $scanning->expire();
        $purged = $scanning->purgeArtifacts();
        $scanning->purgeSnippets();
        $now = now();
        $due = $context->runAsSystem(fn () => ScanProfile::with('asset')->whereIn('schedule', ['diario', 'semanal'])->where('run_hour', $now->hour)->get()
            ->filter(fn (ScanProfile $p) => ($p->schedule === 'diario' || $p->run_weekday === $now->dayOfWeekIso) && (! $p->last_run_at || $p->last_run_at->lt($now->copy()->subHours(20)))));

        $queued = 0;
        foreach ($due as $profile) {
            $context->runForOrg($profile->org_id, function () use ($profile, $scanning, &$queued): void {
                try {
                    $scanning->queue($profile->asset, $profile->schedule, null);
                    $queued++;
                } catch (ValidationException $e) {
                    $this->warn("{$profile->asset->name}: ".collect($e->errors())->flatten()->first());
                }
            });
        }
        $this->info("En cola: {$queued}. Cortados por tiempo: {$expired}. Archivos originales borrados (más de ".Scanning::ARTIFACT_DAYS." días): {$purged}.");

        return self::SUCCESS;
    }
}

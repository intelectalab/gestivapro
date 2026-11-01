<?php

namespace App\Console\Commands;

use App\Jobs\SendScheduledReport;
use App\Models\ReportSchedule;
use App\Support\Tenancy\OrgContext;
use Illuminate\Console\Command;

/** Pone en la cola los reportes programados de hoy: semanales los lunes, mensuales el día 1 (6:00). */
class ReportSchedules extends Command
{
    protected $signature = 'tfa:report-schedules {--force : Enviar todos ahora, sin mirar el día}';

    protected $description = 'Envía por correo los reportes programados que tocan hoy';

    public function handle(OrgContext $context): int
    {
        $freqs = $this->option('force') ? ['semanal', 'mensual'] : array_values(array_filter([today()->isMonday() ? 'semanal' : null, today()->day === 1 ? 'mensual' : null]));
        $n = 0;
        $context->runAsSystem(function () use ($freqs, &$n) {
            ReportSchedule::whereIn('frequency', $freqs)->where(fn ($q) => $q->whereNull('last_sent_at')->orWhere('last_sent_at', '<', today()))->each(function (ReportSchedule $s) use (&$n) {
                SendScheduledReport::dispatch($s->id, $s->org_id);
                $n++;
            });
        });
        $this->line("Reportes en la cola: {$n}.");

        return self::SUCCESS;
    }
}

<?php

namespace App\Jobs;

use App\Models\ReportSchedule;
use App\Models\User;
use App\Support\Mail\OrgMailer;
use App\Support\Reports\Exporter;
use App\Support\Reports\Reports;
use App\Support\Tenancy\OrgContext;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Envía un reporte programado (S8-5) al correo de quien lo programó, con el PDF adjunto, calculado con
 * lo que esa persona ve hoy. Si falla, se reintenta (3 veces) y queda el error en la pantalla Reportes.
 */
class SendScheduledReport implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [300, 900, 3600];

    public function __construct(public int $scheduleId, public string $orgId) {}

    public function handle(OrgContext $context, Reports $reports, Exporter $exporter, OrgMailer $mailer): void
    {
        $context->runForOrg($this->orgId, function () use ($reports, $exporter, $mailer) {
            $s = ReportSchedule::find($this->scheduleId);
            $user = $s ? User::find($s->user_id) : null;
            if (! $s || ! $user) {
                return;
            }
            $from = $s->frequency === 'semanal' ? today()->subWeek()->startOfWeek() : today()->subMonth()->startOfMonth();
            $to = $s->frequency === 'semanal' ? today()->subWeek()->endOfWeek() : today()->subMonth()->endOfMonth();
            try {
                $data = $reports->build($s->report, $user, $s->filters + ['from' => $from->toDateString(), 'to' => $to->toDateString()]);
                $mailer->send($user->email, "Tu reporte {$s->frequency}: {$data['title']}", $data['title'], ['Adjuntamos el reporte '.$s->frequency.' que programaste ('.$from->format('d/m').' – '.$to->format('d/m/Y').').', 'Incluye solo lo que puedes ver en el sistema.'], 'Ver reportes', rtrim((string) config('app.frontend_url'), '/').'/reportes', file: ['name' => 'reporte-'.$s->report.'-'.today()->format('Ymd').'.pdf', 'data' => $exporter->pdf($data), 'mime' => 'application/pdf']);
                $s->forceFill(['last_sent_at' => now(), 'last_error' => null])->save();
            } catch (Throwable $e) {
                $s->forceFill(['last_error' => 'No se pudo enviar: '.mb_substr($e->getMessage(), 0, 200)])->save();
                throw $e;
            }
        });
    }
}

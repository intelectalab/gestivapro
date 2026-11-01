<?php

namespace App\Jobs;

use App\Models\Notice;
use App\Support\Notify\Notifier;
use App\Support\Ops\Incidents;
use App\Support\Tenancy\OrgContext;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Correo de un aviso urgente, por la cola: si el servidor de correo falla, se reintenta (3 veces:
 * al minuto, a los 5 y a los 15). El aviso queda en la campana pase lo que pase.
 */
class SendNoticeEmail implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [60, 300, 900];

    public function __construct(public int $noticeId, public string $orgId) {}

    /** Tras los 3 intentos: queda como incidente de la plataforma (S9-3). */
    public function failed(?Throwable $e): void
    {
        Incidents::record('correo_fallido', 'alerta', 'Un correo de aviso no salió después de 3 intentos'.($e ? ': '.mb_substr(preg_replace('/\S+@\S+/', '[correo]', $e->getMessage()), 0, 200) : ''), null, $this->orgId, 'correo:'.$this->noticeId);
    }

    public function handle(Notifier $notifier, OrgContext $context): void
    {
        $context->runForOrg($this->orgId, function () use ($notifier): void {
            $notice = Notice::find($this->noticeId);
            if ($notice && $notice->emailed_at === null && ! $notice->email_skipped) {
                $notifier->emailNow($notice);
            }
        });
    }
}

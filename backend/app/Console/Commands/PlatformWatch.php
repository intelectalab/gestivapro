<?php

namespace App\Console\Commands;

use App\Mail\NoticeMail;
use App\Models\User;
use App\Support\Ops\ErrorLog;
use App\Support\Ops\Incidents;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Vigilancia de la plataforma (S9-3), cada 5 minutos: runners activos que no responden hace más de
 * 10 minutos (incidente grave y un correo al superadministrador por runner y día), errores que se
 * repiten 10 veces o más en el día, y limpieza de incidentes de más de 180 días.
 */
class PlatformWatch extends Command
{
    protected $signature = 'tfa:platform-watch';

    protected $description = 'Detecta runners caídos y errores repetidos; limpia incidentes viejos';

    public function handle(): int
    {
        $down = DB::table('scan_runners')->where('status', 'activo')->whereNotNull('last_seen_at')->where('last_seen_at', '<', now()->subMinutes(10))->get(['id', 'name', 'org_id', 'last_seen_at']);
        foreach ($down as $r) {
            Incidents::record('runner_caido', 'grave', "El runner «{$r->name}» no responde desde ".date('d/m H:i', strtotime($r->last_seen_at)), null, $r->org_id, 'runner:'.$r->id);
            if (Cache::add('tfa:runner-alert:'.$r->id.':'.today()->toDateString(), 1, now()->endOfDay())) {
                $this->notifyAdmins("Runner sin conexión: {$r->name}", ["El runner «{$r->name}» no responde desde ".date('d/m/Y H:i', strtotime($r->last_seen_at)).'.', 'Los escaneos que le tocaban quedan en cola hasta que vuelva.']);
            }
        }
        foreach (DB::table('error_events')->where('last_at', '>=', today())->where('count', '>=', ErrorLog::REPEATED)->get(['hash', 'class', 'file', 'line', 'count']) as $e) {
            Incidents::record('error_repetido', 'alerta', "{$e->class} en ".basename((string) $e->file).":{$e->line} ({$e->count} veces)", null, null, 'error:'.$e->hash);
        }
        $purged = Incidents::purge();
        $this->line('Runners caídos: '.count($down).". Incidentes viejos borrados: {$purged}.");

        return self::SUCCESS;
    }

    private function notifyAdmins(string $subject, array $lines): void
    {
        foreach (User::where('is_platform_admin', true)->pluck('email') as $email) {
            try {
                Mail::mailer()->to($email)->send(new NoticeMail($subject, $subject, $lines, 'Ver incidentes', rtrim((string) config('app.frontend_url'), '/').'/plataforma/incidentes'));
            } catch (Throwable $e) {
                report($e);
            }
        }
    }
}

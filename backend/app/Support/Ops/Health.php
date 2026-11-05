<?php

namespace App\Support\Ops;

use App\Mail\NoticeMail;
use App\Models\Backup;
use App\Models\User;
use App\Support\Files\Antivirus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Salud de la instalación (S5 · F4): base, cola de trabajos, disco, antivirus, última copia y última
 * prueba de restauración. tfa:health la revisa cada 5 minutos, guarda el resultado en platform_settings y avisa
 * por correo a los superadministradores solo cuando cambia (se cae o se recupera): un aviso por incidente.
 */
class Health
{
    /** @return list<array{key: string, label: string, ok: bool, detail: string}> */
    public function checks(): array
    {
        $checks = [$this->database()];
        if ($checks[0]['ok']) {
            $checks[] = $this->queue();
            $checks[] = $this->lastBackup();
            $checks[] = $this->restoreTest();
        }
        $checks[] = $this->disk();
        $checks[] = $this->antivirus();

        return $checks;
    }

    /**
     * Revisa, guarda el estado y avisa si cambió.
     *
     * @return array{ok: bool, checked_at: string, checks: list<array{key: string, label: string, ok: bool, detail: string}>, since: string|null, notified: bool}
     */
    public function run(): array
    {
        $checks = $this->checks();
        $ok = collect($checks)->every(fn ($c) => $c['ok']);
        foreach (collect($checks)->where('ok', false) as $c) {
            Incidents::record('salud', 'grave', "{$c['label']}: {$c['detail']}", null, null, 'salud:'.$c['key']);
        }
        $previous = $this->stored();
        $wasOk = $previous['ok'] ?? true;
        $changed = $wasOk !== $ok;

        $state = [
            'ok' => $ok,
            'checked_at' => now()->toIso8601String(),
            'checks' => $checks,
            'since' => $changed ? now()->toIso8601String() : ($previous['since'] ?? null),
            'notified' => false,
        ];
        if ($changed) {
            $state['notified'] = $this->notify($ok, $checks);
        }

        try {
            DB::table('platform_settings')->updateOrInsert(['key' => 'health'], ['value' => json_encode($state), 'updated_at' => now()]);
        } catch (Throwable) {
            // Con la base caída no se guarda; el aviso ya salió.
        }

        return $state;
    }

    /** @return array<string, mixed> */
    public function stored(): array
    {
        try {
            return json_decode((string) DB::table('platform_settings')->where('key', 'health')->value('value'), true) ?: [];
        } catch (Throwable) {
            return [];
        }
    }

    /** @param list<array{key: string, label: string, ok: bool, detail: string}> $checks */
    private function notify(bool $ok, array $checks): bool
    {
        try {
            $emails = User::where('is_platform_admin', true)->pluck('email')->all();
        } catch (Throwable) {
            $emails = array_filter(array_map('trim', explode(',', (string) env('HEALTH_ALERT_EMAILS', ''))));
        }
        if ($emails === []) {
            return false;
        }

        $failing = collect($checks)->where('ok', false);
        $subject = $ok ? 'Sello de Software se recuperó' : 'Sello de Software tiene un problema';
        $lines = $ok
            ? ['Todos los chequeos de salud vuelven a estar bien ('.now()->format('d/m/Y H:i').').']
            : array_merge(['Falló al menos un chequeo de salud ('.now()->format('d/m/Y H:i').'):'], $failing->map(fn ($c) => "{$c['label']}: {$c['detail']}")->values()->all(), ['No se volverá a avisar hasta que se recupere.']);

        try {
            foreach ($emails as $email) {
                Mail::mailer()->to($email)->send(new NoticeMail($subject, $subject, $lines, 'Ver Plataforma › Copias', rtrim((string) config('app.frontend_url', config('app.url')), '/').'/plataforma/copias'));
            }

            return true;
        } catch (Throwable $e) {
            report($e);

            return false;
        }
    }

    /** @return array{key: string, label: string, ok: bool, detail: string} */
    private function database(): array
    {
        try {
            $start = microtime(true);
            DB::select('select 1');

            return $this->row('db', 'Base de datos', true, 'Responde en '.max(1, (int) round((microtime(true) - $start) * 1000)).' ms');
        } catch (Throwable) {
            return $this->row('db', 'Base de datos', false, 'No responde');
        }
    }

    /** @return array{key: string, label: string, ok: bool, detail: string} */
    private function queue(): array
    {
        $minutes = (int) config('backup.health.stuck_job_minutes');
        try {
            $stuck = DB::table('jobs')->where('available_at', '<', now()->subMinutes($minutes)->getTimestamp())->count();
            $failed = DB::table('failed_jobs')->where('failed_at', '>=', now()->subDay())->count();
        } catch (Throwable) {
            return $this->row('queue', 'Cola de trabajos', false, 'No se pudo leer la cola');
        }

        return match (true) {
            $stuck > 0 => $this->row('queue', 'Cola de trabajos', false, "{$stuck} trabajo(s) esperan hace más de {$minutes} minutos (¿está corriendo queue:work?)"),
            $failed > 0 => $this->row('queue', 'Cola de trabajos', false, "{$failed} trabajo(s) fallaron en las últimas 24 horas"),
            default => $this->row('queue', 'Cola de trabajos', true, 'Sin trabajos atascados ni fallidos'),
        };
    }

    /** @return array{key: string, label: string, ok: bool, detail: string} */
    private function disk(): array
    {
        $path = storage_path();
        $free = @disk_free_space($path);
        $total = @disk_total_space($path);
        if (! $free || ! $total) {
            return $this->row('disk', 'Espacio en disco', false, 'No se pudo medir');
        }
        $percent = $free / $total * 100;
        $min = (int) config('backup.health.min_free_disk_percent');

        return $this->row('disk', 'Espacio en disco', $percent >= $min, round($percent).' % libre ('.round($free / 1073741824, 1).' GB)'.($percent < $min ? " · mínimo {$min} %" : ''));
    }

    /** @return array{key: string, label: string, ok: bool, detail: string} */
    private function antivirus(): array
    {
        $ok = app(Antivirus::class)->ping();

        return $this->row('antivirus', 'Antivirus de archivos', $ok, $ok ? 'Responde' : 'No responde: los archivos que se suban no se pueden revisar');
    }

    /** @return array{key: string, label: string, ok: bool, detail: string} */
    private function lastBackup(): array
    {
        $hours = (int) config('backup.health.max_backup_age_hours');
        $last = Backup::where('status', 'ok')->latest('created_at')->first();
        $failed = Backup::where('status', 'fallo')->where('created_at', '>', $last?->created_at ?? now()->subYears(10))->latest('created_at')->first();

        return match (true) {
            ! $last => $this->row('backup', 'Última copia', false, $failed ? 'La copia falló: '.$failed->error : 'Todavía no hay copias'),
            $last->created_at->lt(now()->subHours($hours)) => $this->row('backup', 'Última copia', false, 'La última copia correcta es del '.$last->created_at->format('d/m H:i').' (más de '.$hours.' horas)'),
            default => $this->row('backup', 'Última copia', true, 'Del '.$last->created_at->format('d/m H:i')),
        };
    }

    /** @return array{key: string, label: string, ok: bool, detail: string} */
    private function restoreTest(): array
    {
        $days = (int) config('backup.health.max_restore_test_days');
        $last = Backup::whereNotNull('restore_tested_at')->latest('restore_tested_at')->first();

        return match (true) {
            ! $last => $this->row('restore', 'Prueba de restauración', false, 'Todavía no se probó restaurar una copia'),
            ! $last->restore_ok => $this->row('restore', 'Prueba de restauración', false, 'La última prueba falló: '.$last->restore_detail),
            $last->restore_tested_at->lt(now()->subDays($days)) => $this->row('restore', 'Prueba de restauración', false, 'La última prueba es del '.$last->restore_tested_at->format('d/m').' (más de '.$days.' días)'),
            default => $this->row('restore', 'Prueba de restauración', true, 'Correcta el '.$last->restore_tested_at->format('d/m H:i')),
        };
    }

    /** @return array{key: string, label: string, ok: bool, detail: string} */
    private function row(string $key, string $label, bool $ok, string $detail): array
    {
        return compact('key', 'label', 'ok', 'detail');
    }
}

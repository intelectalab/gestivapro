<?php

namespace App\Support\Ops;

use App\Models\Membership;
use App\Models\ScanJob;
use App\Models\User;
use App\Support\Notify\Notifier;
use App\Support\Tenancy\OrgContext;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * S51 (OPI-02) · Operación de la instalación: cuántas tareas de IA corren a la vez (ia_cola_trabajadores, 1 a 4, de fábrica
 * 2) y el estado de las colas (en cola, en curso, atrasados de más de 1 hora y fallidos del día), con un aviso diario al
 * superadministrador si hay trabajos atrasados. Los escaneos ya esperan en su propia cola a que haya un runner libre.
 */
class Operation
{
    public const SETTING = 'ia_cola_trabajadores';

    public const DEFAULT_WORKERS = 2;

    public const MAX_WORKERS = 4;

    /** Un trabajo que espera más que esto está atrasado. */
    public const LATE_MINUTES = 60;

    /** Tareas de IA a la vez. Si la base no responde (por ejemplo al instalar), las de fábrica. */
    public static function workers(): int
    {
        try {
            $value = json_decode((string) DB::table('platform_settings')->where('key', self::SETTING)->value('value'), true) ?: [];
        } catch (Throwable) {
            return self::DEFAULT_WORKERS;
        }

        return max(1, min(self::MAX_WORKERS, (int) ($value['workers'] ?? self::DEFAULT_WORKERS)));
    }

    public static function setWorkers(int $workers, ?int $userId): int
    {
        $workers = max(1, min(self::MAX_WORKERS, $workers));
        DB::table('platform_settings')->updateOrInsert(['key' => self::SETTING], ['value' => json_encode(['workers' => $workers]), 'updated_by' => $userId, 'updated_at' => now()]);

        return $workers;
    }

    /**
     * Cifras de cada cola.
     *
     * @return list<array{key: string, label: string, waiting: int, running: int, late: int, failed_today: int}>
     */
    public function queues(): array
    {
        $late = now()->subMinutes(self::LATE_MINUTES)->getTimestamp();
        $rows = [];
        foreach (['ia' => 'IA (análisis, avance del kit, correcciones)', 'default' => 'General (correos, avisos, sincronización)'] as $queue => $label) {
            $jobs = DB::table('jobs')->where('queue', $queue);
            $rows[] = [
                'key' => $queue, 'label' => $label,
                'waiting' => (clone $jobs)->whereNull('reserved_at')->count(),
                'running' => (clone $jobs)->whereNotNull('reserved_at')->count(),
                'late' => (clone $jobs)->where('created_at', '<', $late)->count(),
                'failed_today' => DB::table('failed_jobs')->where('queue', $queue)->where('failed_at', '>=', today())->count(),
            ];
        }
        $scans = app(OrgContext::class)->runAsSystem(fn () => [
            'waiting' => ScanJob::where('status', 'en_cola')->count(),
            'running' => ScanJob::where('status', 'corriendo')->count(),
            'late' => ScanJob::where('status', 'en_cola')->where('created_at', '<', now()->subMinutes(self::LATE_MINUTES))->count(),
            'failed_today' => ScanJob::where('status', 'fallo')->where('finished_at', '>=', today())->count(),
        ]);
        $rows[] = ['key' => 'escaneos', 'label' => 'Escaneos (los toman los runners)'] + $scans;

        return $rows;
    }

    /** Aviso al superadministrador si hay trabajos atrasados, como máximo uno por día. @return int avisos */
    public function alert(): int
    {
        $late = collect($this->queues())->filter(fn (array $q) => $q['late'] > 0);
        if ($late->isEmpty()) {
            return 0;
        }
        $title = 'Hay trabajos atrasados más de 1 hora: '.$late->map(fn ($q) => "{$q['late']} en {$q['label']}")->implode('; ');
        $sent = 0;
        $context = app(OrgContext::class);
        foreach ($context->runAsSystem(fn () => User::where('is_platform_admin', true)->pluck('id')) as $userId) {
            $orgId = $context->runAsSystem(fn () => Membership::where('user_id', $userId)->where('status', 'activa')->orderBy('created_at')->value('org_id'));
            if ($orgId) {
                $sent += $context->runForOrg($orgId, fn () => app(Notifier::class)->send([$userId], 'platform_ops', mb_substr($title, 0, 250), '/plataforma/operacion', null, true, 'operacion:'.today()->toDateString(), $orgId));
            }
        }

        return $sent;
    }
}

<?php

namespace App\Console\Commands;

use App\Models\AiEvalSchedule;
use App\Models\AiVerification;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\User;
use App\Support\Ai\EvalProfiles;
use App\Support\Ops\Operation;
use App\Support\Tenancy\OrgContext;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use RuntimeException;

/**
 * S49 (IAJ-02) · Cada 5 minutos: corre los perfiles de evaluación programados cuya hora llegó. Antes de cada corrida se
 * estima; si no cabe en el tope del proyecto no arranca («No iniciada por tope») y se avisa al líder. Los proyectos
 * archivados o en pausa no corren. La corrida queda a nombre de quien la programó (o del líder del proyecto).
 *
 * S51 (OPI-02): corren a la vez como máximo tantas corridas programadas como tareas de IA (ia_cola_trabajadores). Las demás
 * esperan 15 minutos y vuelven a intentar hasta las 06:00 de Lima (o hasta 4 horas si su hora no era de noche); si no
 * alcanzan, quedan «No iniciada: se acabó la ventana nocturna» y se avisa al líder.
 */
class AiSchedules extends Command
{
    protected $signature = 'tfa:ai-schedules';

    protected $description = 'Corre los perfiles de evaluación con IA programados';

    public const RETRY_MINUTES = 15;

    public function handle(OrgContext $context, EvalProfiles $profiles): int
    {
        $cap = Operation::workers();
        $running = $context->runAsSystem(fn () => AiVerification::whereNotNull('schedule_id')->whereIn('status', ['en_cola', 'corriendo'])->count());
        $started = 0;
        $waiting = 0;
        foreach ($context->runAsSystem(fn () => Organization::where('status', 'activa')->pluck('id')) as $orgId) {
            $context->runForOrg($orgId, function () use ($profiles, $orgId, $cap, &$running, &$started, &$waiting): void {
                $due = AiEvalSchedule::where('frequency', '!=', 'manual')->whereNotNull('next_run_at')->where('next_run_at', '<=', now())->with(['project', 'profile'])->orderBy('next_run_at')->get();
                foreach ($due as $schedule) {
                    if (! $schedule->project || ! $schedule->profile || in_array($schedule->project->status, ['archivado', 'pausado'], true)) {
                        $schedule->forceFill(['next_run_at' => EvalProfiles::nextRun($schedule, now()->addMinute()), 'pending_since' => null])->save();

                        continue;
                    }
                    $slot = $schedule->pending_since ?? $schedule->next_run_at;
                    if ($running >= $cap) {
                        $retry = now()->addMinutes(self::RETRY_MINUTES);
                        if ($retry->gt(self::deadline($slot))) {
                            $schedule->forceFill(['next_run_at' => EvalProfiles::nextRun($schedule, now()->addMinute()), 'pending_since' => null])->save();
                            $profiles->finish($schedule, 'ventana', 'No iniciada: se acabó la ventana nocturna (había otras corridas en curso).', null, true);
                        } else {
                            AiEvalSchedule::whereKey($schedule->id)->update(['next_run_at' => $retry, 'pending_since' => $slot]);
                            $waiting++;
                        }

                        continue;
                    }
                    // Se mueve la próxima hora antes de correr: si algo falla, no se repite cada 5 minutos.
                    $taken = AiEvalSchedule::whereKey($schedule->id)->where('next_run_at', $schedule->next_run_at)
                        ->update(['next_run_at' => EvalProfiles::nextRun($schedule, now()->addMinute()), 'pending_since' => null]);
                    if ($taken === 0) {
                        continue;
                    }
                    $user = $this->runAs($schedule, $orgId);
                    if (! $user) {
                        $schedule->forceFill(['last_run_at' => now(), 'last_status' => 'error', 'last_message' => 'Nadie activo a cuyo nombre correrla: vuelve a guardar la programación.'])->save();

                        continue;
                    }
                    try {
                        $profiles->run($schedule, $user, true);
                        $started++;
                        $running++;
                    } catch (RuntimeException) {
                        // Ya quedó anotado en la programación y se avisó al líder.
                    }
                }
            });
        }
        $this->line("Corridas programadas iniciadas: {$started}. Esperando turno: {$waiting}.");

        return self::SUCCESS;
    }

    /** Hasta cuándo puede esperar turno: las 06:00 de Lima si su hora era de noche; si no, 4 horas. */
    public static function deadline(Carbon $slot): Carbon
    {
        $local = $slot->copy()->setTimezone(AiEvalSchedule::TIMEZONE);
        if ($local->hour < 6) {
            return $local->copy()->setTime(6, 0)->setTimezone(config('app.timezone'));
        }

        return $slot->copy()->addHours(4);
    }

    private function runAs(AiEvalSchedule $schedule, string $orgId): ?User
    {
        foreach ([$schedule->updated_by, $schedule->project->lead_id] as $id) {
            if ($id && Membership::where('org_id', $orgId)->where('user_id', $id)->where('status', 'activa')->exists()) {
                return User::find($id);
            }
        }

        return null;
    }
}

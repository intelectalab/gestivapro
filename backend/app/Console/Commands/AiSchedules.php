<?php

namespace App\Console\Commands;

use App\Models\AiEvalSchedule;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\User;
use App\Support\Ai\EvalProfiles;
use App\Support\Tenancy\OrgContext;
use Illuminate\Console\Command;
use RuntimeException;

/**
 * S49 (IAJ-02) · Cada 5 minutos: corre los perfiles de evaluación programados cuya hora llegó. Antes de cada corrida se
 * estima; si no cabe en el tope del proyecto no arranca («No iniciada por tope») y se avisa al líder. Los proyectos
 * archivados o en pausa no corren. La corrida queda a nombre de quien la programó (o del líder del proyecto).
 */
class AiSchedules extends Command
{
    protected $signature = 'tfa:ai-schedules';

    protected $description = 'Corre los perfiles de evaluación con IA programados';

    public function handle(OrgContext $context, EvalProfiles $profiles): int
    {
        $started = 0;
        foreach ($context->runAsSystem(fn () => Organization::where('status', 'activa')->pluck('id')) as $orgId) {
            $started += $context->runForOrg($orgId, function () use ($profiles, $orgId): int {
                $count = 0;
                $due = AiEvalSchedule::where('frequency', '!=', 'manual')->whereNotNull('next_run_at')->where('next_run_at', '<=', now())->with(['project', 'profile'])->orderBy('next_run_at')->get();
                foreach ($due as $schedule) {
                    // Se mueve la próxima hora antes de correr: si algo falla, no se repite cada 5 minutos.
                    $taken = AiEvalSchedule::whereKey($schedule->id)->where('next_run_at', $schedule->next_run_at)->update(['next_run_at' => EvalProfiles::nextRun($schedule, now()->addMinute())]);
                    if ($taken === 0 || ! $schedule->project || ! $schedule->profile || in_array($schedule->project->status, ['archivado', 'pausado'], true)) {
                        continue;
                    }
                    $user = $this->runAs($schedule, $orgId);
                    if (! $user) {
                        $schedule->forceFill(['last_run_at' => now(), 'last_status' => 'error', 'last_message' => 'Nadie activo a cuyo nombre correrla: vuelve a guardar la programación.'])->save();

                        continue;
                    }
                    try {
                        $profiles->run($schedule, $user, true);
                        $count++;
                    } catch (RuntimeException) {
                        // Ya quedó anotado en la programación y se avisó al líder.
                    }
                }

                return $count;
            });
        }
        $this->line("Corridas programadas iniciadas: {$started}.");

        return self::SUCCESS;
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

<?php

namespace App\Console\Commands;

use App\Models\Issue;
use App\Models\Organization;
use App\Models\Project;
use App\Support\Automation\Automations;
use App\Support\Notify\Notifier;
use App\Support\Organizations\OrgSettings;
use App\Support\Tenancy\OrgContext;
use Illuminate\Console\Command;

/**
 * Recordatorios (S7b-3), cada día a las 7:45 (antes del resumen de las 8:00), en cada organización:
 *  - resumen de mis tareas (diario, o los lunes si es semanal);
 *  - incidencias que vencen en N días (aviso a quien la tiene asignada);
 *  - disparador «vence mañana» de las reglas de automatización.
 * Cada persona apaga por correo los que no quiere (Notificaciones); los avisos quedan en la campana.
 */
class Reminders extends Command
{
    protected $signature = 'tfa:reminders';

    protected $description = 'Recordatorios diarios: resumen de tareas e incidencias por vencer';

    public function handle(OrgContext $context, Notifier $notifier, OrgSettings $settings, Automations $automations): int
    {
        foreach ($context->runAsSystem(fn () => Organization::where('status', 'activa')->pluck('id')) as $orgId) {
            $context->runForOrg($orgId, function () use ($notifier, $settings, $automations) {
                $r = $settings->get('reminders');
                $active = Project::where('status', '!=', 'archivado')->get()->keyBy('id');
                $open = fn () => Issue::whereIn('project_id', $active->keys())->whereNotNull('assignee_id')->whereHas('status', fn ($q) => $q->where('category', '!=', 'terminado'));
                $sent = 0;

                if ($r['summary'] === 'diario' || ($r['summary'] === 'semanal' && today()->isMonday())) {
                    $open()->get(['id', 'assignee_id', 'due_on'])->groupBy('assignee_id')->each(function ($rows, $userId) use ($notifier, &$sent) {
                        $soon = $rows->filter(fn ($i) => $i->due_on && $i->due_on->lte(today()->endOfWeek()))->count();
                        $sent += $notifier->send([$userId], 'task_summary', "Tienes {$rows->count()} incidencias abiertas".($soon ? " ({$soon} vencen esta semana)" : ''), '/mi-trabajo', null, false, 'summary:'.$userId.':'.today()->toDateString());
                    });
                }
                if ((int) $r['due_days'] > 0) {
                    $open()->whereDate('due_on', today()->addDays((int) $r['due_days']))->get()->each(function (Issue $i) use ($notifier, $active, &$sent) {
                        $p = $active[$i->project_id];
                        $sent += $notifier->send([$i->assignee_id], 'issue_due_soon', "{$p->key}-{$i->number} vence el {$i->due_on->format('d/m')}: {$i->title}", "/proyectos/{$p->key}/incidencias/{$i->number}", $p, false, "due:{$i->id}:{$i->due_on->toDateString()}");
                    });
                }
                Issue::whereIn('project_id', $active->keys())->whereDate('due_on', today()->addDay())->whereHas('status', fn ($q) => $q->where('category', '!=', 'terminado'))->get()
                    ->each(fn (Issue $i) => $automations->fire($active[$i->project_id], 'issue_due_tomorrow', ['issue' => $i->setRelation('project', $active[$i->project_id])]));

                $this->line("Recordatorios: {$sent}.");
            });
        }

        return self::SUCCESS;
    }
}

<?php

namespace App\Console\Commands;

use App\Models\Finding;
use App\Models\Organization;
use App\Models\Project;
use App\Support\Ai\AiBudget;
use App\Support\Delivery\DeliverySettings;
use App\Support\Delivery\Findings;
use App\Support\Delivery\GateExceptions;
use App\Support\Delivery\Standard;
use App\Support\Notify\Notifier;
use App\Support\Organizations\OrgSettings;
use App\Support\Tenancy\OrgContext;
use Illuminate\Console\Command;

/**
 * Revisión diaria de S5 (7:30, antes del resumen de las 8:00), en cada organización:
 *  - riesgos aceptados vencidos vuelven a abrirse;
 *  - avisos de plazos de corrección que vencen en 3 días o ya vencieron (uno por hallazgo);
 *  - avisos de entregas con puntos pendientes N días antes (según «Seguridad y entrega»).
 */
class DeliveryDaily extends Command
{
    protected $signature = 'tfa:delivery-daily';

    protected $description = 'Avisos diarios de plazos de hallazgos y entregas; reabre riesgos aceptados vencidos';

    public function handle(OrgContext $context, Findings $findings, Notifier $notifier, Standard $standard): int
    {
        // S29 (ENT-03): las excepciones de la compuerta que vencieron vuelven a bloquear.
        app(GateExceptions::class)->expire();
        // S30 (SUP-01): entradas y salidas de la IA se borran a los 90 días (el registro de la evaluación queda).
        AiBudget::purgeOld();

        $orgs = $context->runAsSystem(fn () => Organization::where('status', 'activa')->pluck('id'));
        foreach ($orgs as $orgId) {
            $context->runForOrg($orgId, function () use ($orgId, $findings, $notifier, $standard): void {
                $reopened = $findings->expireDecisions();
                $sla = 0;

                Finding::with('project')->whereIn('status', Finding::OPEN)->whereNotNull('due_on')->whereDate('due_on', '<=', today()->addDays((int) app(OrgSettings::class)->get('reminders')['sla_days']))->get()
                    ->groupBy('project_id')->each(function ($rows) use ($notifier, &$sla): void {
                        $project = $rows->first()->project;
                        foreach ($rows as $f) {
                            $overdue = $f->due_on->lt(today());
                            $kind = $overdue ? 'finding_sla_overdue' : 'finding_sla_soon';
                            $title = $overdue ? "Venció el plazo de corrección del hallazgo #{$f->id} ({$project->key}): {$f->title}" : "El plazo del hallazgo #{$f->id} ({$project->key}) vence el {$f->due_on->format('d/m')}: {$f->title}";
                            $sla += $notifier->send($notifier->projectLeads($project, $f->assignee_id), $kind, $title, "/proyectos/{$project->key}/seguridad/hallazgos/{$f->id}", $project, false, "finding:{$f->id}:{$kind}");
                        }
                    });

                $warnDays = (int) DeliverySettings::forOrg($orgId)['warn_days'];
                $deliveries = 0;
                foreach (Project::where('status', '!=', 'archivado')->where('apply_delivery_standard', true)->get() as $project) {
                    $eval = $standard->evaluate($project);
                    $date = $eval['version']['release_on'] ?? null;
                    if (! $date || $eval['light'] === 'verde' || $eval['override'] || $date < today()->toDateString() || $date > today()->addDays($warnDays)->toDateString()) {
                        continue;
                    }
                    $name = $eval['version']['name'];
                    $color = $eval['light'] === 'rojo' ? 'en rojo' : 'en ámbar';
                    $deliveries += $notifier->send([...$notifier->projectLeads($project), ...$notifier->reviewers($orgId)], 'delivery_warning',
                        "La entrega {$name} de {$project->name} está {$color} ({$eval['pass_count']} de {$eval['total']} puntos; entrega el ".date('d/m', strtotime($date)).')',
                        "/proyectos/{$project->key}/entrega", $project, false, "delivery:{$eval['version']['id']}:{$eval['light']}");
                }

                $this->line("Organización {$orgId}: {$reopened} riesgos reabiertos, {$sla} avisos de plazo, {$deliveries} avisos de entrega.");
            });
        }

        return self::SUCCESS;
    }
}

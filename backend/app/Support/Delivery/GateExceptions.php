<?php

namespace App\Support\Delivery;

use App\Models\Delivery;
use App\Models\GateException;
use App\Models\IssueType;
use App\Models\Project;
use App\Models\ScanJob;
use App\Models\User;
use App\Support\Audit\AuditLogger;
use App\Support\Integrations\Webhooks;
use App\Support\Notify\Notifier;
use App\Support\Projects\IssueService;
use App\Support\Projects\ProjectAccess;
use App\Support\Tenancy\OrgContext;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * S29 (ENT-03, RN-165): excepciones de la compuerta. Dejan pasar UN control de UNA entrega (o de una versión,
 * ENT-04) con motivo, responsable, riesgo residual y vencimiento (30 días de fábrica, 90 como máximo).
 *  - Nunca hay excepción para un secreto expuesto (control escaneo_secretos).
 *  - Las de un control que falla por un hallazgo crítico, o de un expediente de nivel crítico, piden
 *    «Dar excepciones críticas» (el líder no lo tiene de fábrica; el Director técnico y el Administrador sí).
 *  - Al vencer: pasa a «vencida», el control vuelve a bloquear, se crea una incidencia de seguimiento para el
 *    responsable y se envía el evento gate_exception.expired.
 */
class GateExceptions
{
    public const DEFAULT_DAYS = 30;

    public const MAX_DAYS = 90;

    public const NEVER = ['escaneo_secretos'];

    public function __construct(private readonly ProjectAccess $access, private readonly AuditLogger $audit) {}

    /** @param  array{control: string, reason: string, owner_id: int, residual_risk: string, days?: int|null}  $data */
    public function create(Project $project, ?Delivery $delivery, ?int $versionId, array $data, User $actor): GateException
    {
        if (in_array($data['control'], self::NEVER, true)) {
            throw ValidationException::withMessages(['control' => 'Un secreto expuesto nunca tiene excepción: hay que rotarlo y quitarlo del código.']);
        }
        $level = DeliveryGate::settings($project->id)->risk_level;
        $critical = $level === 'critico' || ($delivery && $this->failsByCritical($delivery, $data['control']));
        if ($critical && ! $this->access->can($actor, $project, 'delivery_exception_critical')) {
            throw ValidationException::withMessages(['control' => 'Esta excepción es crítica (hallazgo crítico o expediente de nivel crítico): la da quien tiene «Dar excepciones críticas».']);
        }
        if (! $this->access->can(User::find($data['owner_id']) ?? $actor, $project, 'view')) {
            throw ValidationException::withMessages(['owner_id' => 'El responsable tiene que ser parte del proyecto.']);
        }
        $days = (int) ($data['days'] ?? self::DEFAULT_DAYS);
        $exception = new GateException([
            'project_id' => $project->id, 'delivery_id' => $delivery?->id, 'version_id' => $versionId, 'control' => $data['control'],
            'reason' => trim($data['reason']), 'owner_id' => $data['owner_id'], 'residual_risk' => $data['residual_risk'],
            'expires_on' => today()->addDays(max(1, min(self::MAX_DAYS, $days))), 'status' => 'vigente', 'created_by' => $actor->id,
        ]);
        $exception->org_id = $project->org_id;
        $exception->save();
        $where = $delivery ? "el expediente {$delivery->label()}" : 'la liberación de la versión';
        $this->audit->record('delivery.exception', "Dio una excepción del control «{$data['control']}» para {$where} de {$project->key} hasta el {$exception->expires_on->format('d/m/Y')}", $exception, null, $exception->only(['control', 'reason', 'owner_id', 'residual_risk']) + ['expires_on' => $exception->expires_on->toDateString(), 'critical' => $critical]);
        if ($delivery) {
            app(DeliveryGate::class)->evaluate($delivery, refresh: false);
        }

        return $exception;
    }

    public static function active(?int $deliveryId, string $control, ?int $versionId = null): ?GateException
    {
        return GateException::where('control', $control)->where('status', 'vigente')->whereDate('expires_on', '>=', today())
            ->when($deliveryId, fn ($q) => $q->where('delivery_id', $deliveryId), fn ($q) => $q->where('version_id', $versionId))->first();
    }

    /** ¿El control falla por un hallazgo crítico nuevo? */
    private function failsByCritical(Delivery $delivery, string $control): bool
    {
        $job = ScanJob::where('asset_id', $delivery->asset_id)->where('commit_sha', $delivery->head_sha)->where('status', 'terminado')->where('scope', '!=', 'revision')->orderByDesc('id')->first();

        return str_starts_with($control, 'escaneo_') && collect((array) ($job?->branch_diff['new'] ?? []))->contains(fn ($f) => ($f['severity'] ?? '') === 'critica');
    }

    /** Cron diario: las vencidas vuelven a bloquear y dejan una incidencia de seguimiento. */
    public function expire(): int
    {
        $context = app(OrgContext::class);
        $due = $context->runAsSystem(fn () => GateException::where('status', 'vigente')->whereDate('expires_on', '<', today())->get());
        foreach ($due as $exception) {
            $context->runForOrg($exception->org_id, function () use ($exception): void {
                $project = Project::find($exception->project_id);
                $owner = User::find($exception->owner_id);
                $type = IssueType::where('key', 'tarea')->first() ?? IssueType::orderBy('id')->first();
                $issue = $project && $owner && $type ? app(IssueService::class)->create($project, [
                    'type_id' => $type->id,
                    'title' => Str::limit("Corregir antes de que venza otra vez: control {$exception->control}", 200, ''),
                    'description' => "Venció la excepción #{$exception->id} del control «{$exception->control}» (riesgo residual {$exception->residual_risk}).\n\n**Motivo de la excepción:** {$exception->reason}\n\nEl control vuelve a bloquear la entrega hasta corregirlo.",
                    'priority' => $exception->residual_risk === 'alto' ? 'alta' : 'media',
                    'assignee_id' => $owner->id,
                ], $owner) : null;
                $exception->forceFill(['status' => 'vencida', 'issue_id' => $issue?->id])->save();
                if ($project && $owner) {
                    $notifier = app(Notifier::class);
                    $notifier->send([$owner->id, ...$notifier->projectLeads($project)], 'delivery_warning', "{$project->key}: venció la excepción del control «{$exception->control}»", $issue ? "/proyectos/{$project->key}/incidencias/{$issue->number}" : "/proyectos/{$project->key}/entregas", $project, true, "gate-exception:{$exception->id}");
                    Webhooks::dispatch($project, 'gate_exception.expired', "Venció la excepción del control {$exception->control}", ['control' => $exception->control, 'exception' => $exception->id]);
                }
                if ($exception->delivery_id && ($delivery = Delivery::find($exception->delivery_id))) {
                    app(DeliveryGate::class)->evaluate($delivery, refresh: false);
                }
            });
        }

        return $due->count();
    }
}

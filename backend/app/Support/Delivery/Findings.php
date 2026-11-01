<?php

namespace App\Support\Delivery;

use App\Models\Finding;
use App\Models\FindingEvent;
use App\Models\Issue;
use App\Models\IssueType;
use App\Models\Label;
use App\Models\User;
use App\Support\Notify\Notifier;
use App\Support\Projects\Activities;
use App\Support\Projects\IssueService;
use App\Support\Projects\ProjectAccess;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Atención de hallazgos (S5-2 a S5-5):
 *  - Nuevo → En corrección (al asignar o crear la incidencia) → Corregido (por verificar) → Cerrado;
 *  - solo el escaneo cierra: si el motor ya no lo ve, se cierra; si lo vuelve a ver, se reabre;
 *  - Falso positivo (silencia esa huella) y Riesgo aceptado (vence en máximo 365 días y se reabre)
 *    piden «Aceptar riesgos» y una justificación;
 *  - cada cambio queda en el historial del hallazgo.
 */
class Findings
{
    public function __construct(private readonly IssueService $issues, private readonly ProjectAccess $access, private readonly Notifier $notifier) {}

    /** Plazo de corrección: desde la primera vez que se vio, según la prioridad (S5-3). */
    public static function dueOn(string $orgId, string $priority, ?Carbon $firstSeen): string
    {
        return ($firstSeen ?? now())->copy()->addDays(DeliverySettings::slaDays($orgId, $priority))->toDateString();
    }

    public static function log(Finding $finding, ?User $actor, string $text): void
    {
        $event = new FindingEvent(['finding_id' => $finding->id, 'user_id' => $actor?->id, 'text' => Str::limit($text, 495)]);
        $event->org_id = $finding->org_id;
        $event->save();
    }

    public function assign(Finding $finding, ?User $assignee, User $actor): void
    {
        if ($assignee && ! $this->access->can($assignee, $finding->project, 'sec_view')) {
            throw new RuntimeException('Esa persona no ve la seguridad de este proyecto.');
        }
        $finding->assignee_id = $assignee?->id;
        if ($assignee && $finding->status === 'nuevo') {
            $finding->status = 'en_correccion';
        }
        $finding->save();
        self::log($finding, $actor, $assignee ? "Asignó a {$assignee->name}" : 'Quitó el responsable');
        if ($assignee && $assignee->id !== $actor->id) {
            $this->notifier->send([$assignee->id], 'finding_assigned', "Te asignaron el hallazgo #{$finding->id}: {$finding->title}", $this->link($finding), $finding->project, false, "finding:{$finding->id}:assigned:{$assignee->id}:".now()->timestamp);
        }
    }

    /** Cambios de estado a mano: en corrección, corregido (por verificar) o volver a nuevo. Cerrar lo hace el escaneo. */
    public function setStatus(Finding $finding, string $status, User $actor): void
    {
        $allowed = ['nuevo', 'en_correccion', 'corregido'];
        if (! in_array($status, $allowed, true)) {
            throw new RuntimeException('Ese estado no se pone a mano: lo cierra el escaneo cuando el motor ya no lo encuentra.');
        }
        if (! $finding->isOpen()) {
            throw new RuntimeException('Primero quita la decisión (falso positivo o riesgo aceptado).');
        }
        if ($finding->status === $status) {
            return;
        }
        $finding->forceFill(['status' => $status, 'fixed_at' => $status === 'corregido' ? now() : null])->save();
        self::log($finding, $actor, $status === 'corregido' ? 'Lo marcó como corregido; el próximo escaneo lo confirma' : 'Cambió el estado a '.mb_strtolower(Finding::STATUSES[$status]));
    }

    /** Falso positivo o riesgo aceptado (S5-4). */
    public function decide(Finding $finding, string $decision, string $reason, ?string $expiresOn, User $actor): void
    {
        $finding->forceFill([
            'status' => $decision,
            'decision_reason' => $reason,
            'decision_expires_on' => $decision === 'riesgo_aceptado' ? $expiresOn : null,
            'decided_by' => $actor->id,
            'decided_at' => now(),
            'fixed_at' => null,
        ])->save();
        $text = $decision === 'falso_positivo'
            ? 'Lo marcó como falso positivo: '.$reason
            : 'Aceptó el riesgo hasta el '.Carbon::parse($expiresOn)->format('d/m/Y').': '.$reason;
        self::log($finding, $actor, $text);
        Activities::log($finding->project, null, 'security.decision', ($decision === 'falso_positivo' ? 'Marcó como falso positivo' : 'Aceptó el riesgo de')." el hallazgo #{$finding->id} ({$finding->title})");
    }

    public function revokeDecision(Finding $finding, User $actor): void
    {
        $finding->forceFill(['status' => $finding->assignee_id ? 'en_correccion' : 'nuevo', 'decision_reason' => null, 'decision_expires_on' => null, 'decided_by' => null, 'decided_at' => null])->save();
        self::log($finding, $actor, 'Quitó la decisión: el hallazgo vuelve a estar abierto');
    }

    /** Crea una incidencia «Bug» con la etiqueta «seguridad», vinculada al hallazgo (S5-5). */
    public function createIssue(Finding $finding, User $actor): Issue
    {
        if ($finding->issue_id && $finding->issue) {
            throw new RuntimeException("Este hallazgo ya tiene la incidencia {$finding->issue->key()}.");
        }
        $project = $finding->project;

        return DB::transaction(function () use ($finding, $project, $actor): Issue {
            $type = IssueType::where('key', 'bug')->first() ?? IssueType::orderBy('id')->firstOrFail();
            $label = Label::firstOrCreate(['project_id' => $project->id, 'name' => 'seguridad'], ['color' => '#B42318']);
            $where = $finding->file ? $finding->file.($finding->line ? ", línea {$finding->line}" : '') : ($finding->location ?? $finding->package ?? '');
            $issue = $this->issues->create($project, [
                'type_id' => $type->id,
                'title' => Str::limit('Corregir: '.$finding->title, 200, ''),
                'description' => "Hallazgo de seguridad #{$finding->id} (prioridad ".mb_strtolower(Finding::LEVELS_NAMES[$finding->priority] ?? $finding->priority).").\n\n"
                    .($where ? "**Dónde:** {$where}\n\n" : '')
                    .($finding->cwe ? "**Tipo de debilidad:** {$finding->cwe}\n\n" : '')
                    .'**Plazo de corrección:** '.($finding->due_on?->format('d/m/Y') ?? '—')."\n\nAl terminar esta incidencia, el hallazgo pasa a «Corregido (por verificar)» y el próximo escaneo lo cierra.",
                'priority' => $finding->priority,
                'assignee_id' => $finding->assignee_id,
                'due_on' => $finding->due_on?->toDateString(),
                'label_ids' => [$label->id],
            ], $actor);
            $finding->forceFill(['issue_id' => $issue->id, 'status' => $finding->status === 'nuevo' ? 'en_correccion' : $finding->status])->save();
            self::log($finding, $actor, "Creó la incidencia {$issue->key()}");

            return $issue;
        });
    }

    /** Al terminar una incidencia vinculada, sus hallazgos abiertos pasan a «Corregido (por verificar)». */
    public static function issueFinished(Issue $issue): void
    {
        Finding::where('issue_id', $issue->id)->whereIn('status', ['nuevo', 'en_correccion'])->get()->each(function (Finding $f) use ($issue): void {
            $f->forceFill(['status' => 'corregido', 'fixed_at' => now()])->save();
            self::log($f, null, "La incidencia {$issue->key()} terminó: queda corregido hasta que el escaneo lo confirme");
        });
    }

    /** Riesgos aceptados vencidos: vuelven a abrirse (los corre el comando diario). */
    public function expireDecisions(): int
    {
        $count = 0;
        Finding::with('project')->where('status', 'riesgo_aceptado')->whereDate('decision_expires_on', '<', today())->each(function (Finding $f) use (&$count): void {
            $f->forceFill(['status' => $f->assignee_id ? 'en_correccion' : 'nuevo', 'decision_expires_on' => null])->save();
            self::log($f, null, 'Venció el riesgo aceptado: el hallazgo vuelve a estar abierto');
            $this->notifier->send($this->notifier->projectLeads($f->project, $f->assignee_id), 'finding_reopened', "Venció el riesgo aceptado del hallazgo #{$f->id}: {$f->title}", $this->link($f), $f->project, false, "finding:{$f->id}:expired:".today()->toDateString());
            $count++;
        });

        return $count;
    }

    public function link(Finding $finding): string
    {
        return "/proyectos/{$finding->project->key}/seguridad/hallazgos/{$finding->id}";
    }
}

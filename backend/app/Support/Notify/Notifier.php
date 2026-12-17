<?php

namespace App\Support\Notify;

use App\Jobs\SendNoticeEmail;
use App\Mail\NoticeMail;
use App\Models\Membership;
use App\Models\Notice;
use App\Models\NoticePref;
use App\Models\Project;
use App\Models\ProjectMember;
use App\Models\RolePermission;
use App\Models\User;
use App\Support\Mail\OrgMailer;
use App\Support\Mail\Templates;
use App\Support\Tenancy\OrgContext;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Avisos (S5-10): quedan en la campana y, según las preferencias de cada persona, van por correo.
 *  - urgentes (hallazgo crítico nuevo, cuenta bloqueada, ingreso desde un equipo nuevo): el correo sale al momento;
 *  - el resto se junta en un resumen diario a las 8:00 (comando tfa:notices-digest);
 *  - los avisos de seguridad de la cuenta no se pueden apagar.
 * Cada aviso puede llevar una clave para no repetirse (por ejemplo, el mismo plazo vencido).
 */
class Notifier
{
    /** Tipo => [nombre que ve la persona, se puede apagar el correo]. */
    public const KINDS = [
        'finding_critical' => ['Hallazgo crítico nuevo', true],
        'finding_assigned' => ['Te asignaron un hallazgo', true],
        'finding_sla_soon' => ['Plazo de corrección por vencer', true],
        'finding_sla_overdue' => ['Plazo de corrección vencido', true],
        'finding_reopened' => ['Riesgo aceptado vencido', true],
        'delivery_warning' => ['Entrega próxima con puntos pendientes', true],
        'delivery_forced' => ['Entrega forzada', true],
        'risk_high' => ['Riesgo alto en un proyecto', true],
        'form_submission' => ['Nuevo envío de un formulario', true],
        'issue_assigned' => ['Te asignaron una incidencia', true],
        'issue_followed' => ['Cambios en incidencias que sigues', true],
        'mention' => ['Te mencionaron', true],
        'issue_due_soon' => ['Incidencias por vencer', true],
        'automation' => ['Avisos de reglas de automatización', true],
        'task_summary' => ['Resumen de mis tareas', true],
        'sbom_vuln' => ['Vulnerabilidad nueva en un componente', true],
        'audit_update' => ['Cambios en auditorías donde participo', true],
        'ai_risk_high' => ['Riesgo alto de código hecho con IA', true],
        'ai_generator' => ['Una IA no registrada firma commits del proyecto', false],
        'help_query' => ['Consultas a una persona y sus respuestas', true],
        'ai_schedule' => ['Evaluaciones con IA programadas que no arrancaron', true],
        'portfolio_alert' => ['Cartera: un proyecto se detuvo o empeoró', true],
        'portfolio_weekly' => ['Cartera: resumen semanal de los lunes', true],
        'platform_ops' => ['Plataforma: trabajos atrasados en las colas', false],
        'domain_check' => ['Verificación del dominio de un sitio a escanear', true],
        'billing' => ['Plan y pagos: prueba, cobros, límites y solo lectura', false],
        'account_locked' => ['Tu cuenta se bloqueó por intentos fallidos', false],
        'new_device' => ['Ingreso desde un equipo nuevo', false],
    ];

    public function __construct(private readonly OrgMailer $mailer, private readonly OrgContext $context) {}

    /**
     * @param  iterable<int>  $userIds
     */
    public function send(iterable $userIds, string $kind, string $title, ?string $link, ?Project $project, bool $urgent, ?string $subjectKey = null, ?string $orgId = null): int
    {
        $orgId ??= $project?->org_id ?? $this->context->orgId();
        $sent = 0;
        foreach (collect($userIds)->filter()->unique() as $userId) {
            $notice = new Notice(['user_id' => $userId, 'kind' => $kind, 'subject_key' => $subjectKey ? mb_substr($subjectKey, 0, 80) : null, 'title' => mb_substr($title, 0, 255), 'link' => $link, 'project_id' => $project?->id, 'urgent' => $urgent]);
            $notice->org_id = $orgId;
            try {
                DB::transaction(fn () => $notice->save());
            } catch (UniqueConstraintViolationException) {
                continue; // Ese aviso ya se dio.
            }
            $sent++;
            if ($urgent) {
                SendNoticeEmail::dispatch($notice->id, $orgId); // por la cola, con reintentos (S7b-2)
            }
        }

        return $sent;
    }

    /**
     * Aviso de seguridad de la cuenta (bloqueo, equipo nuevo): no es de una organización, así que queda en la
     * campana de cada organización activa de la persona y sale un solo correo, con el servidor de la plataforma.
     */
    public function accountAlert(User $user, string $kind, string $title, array $lines): void
    {
        $orgIds = $this->context->runAsSystem(fn () => Membership::where('user_id', $user->id)->where('status', 'activa')->pluck('org_id'));
        foreach ($orgIds as $orgId) {
            $this->context->runAsSystem(function () use ($user, $kind, $title, $orgId): void {
                $notice = new Notice(['user_id' => $user->id, 'kind' => $kind, 'title' => mb_substr($title, 0, 255), 'link' => '/cuenta', 'urgent' => true, 'email_skipped' => true]);
                $notice->org_id = $orgId;
                $notice->save();
            });
        }
        try {
            Mail::mailer()->to($user->email)->send(new NoticeMail($title, $title, $lines, 'Revisar mi cuenta', $this->url('/cuenta')));
        } catch (Throwable $e) {
            report($e);
        }
    }

    /** Correo inmediato de un aviso urgente (si la persona no lo apagó). */
    public function emailNow(Notice $notice): void
    {
        $user = User::find($notice->user_id);
        if (! $user || ! $this->wantsEmail($user->id, $notice->org_id, $notice->kind)) {
            $notice->forceFill(['email_skipped' => true])->save();

            return;
        }
        $this->context->runForOrg($notice->org_id, function () use ($user, $notice) {
            $template = Templates::BY_NOTICE[$notice->kind] ?? null;
            $t = $template ? Templates::render($template, ['nombre' => $user->name, 'titulo' => $notice->title, 'proyecto' => $notice->project_id ? (string) Project::whereKey($notice->project_id)->value('name') : '', 'clave' => '', 'version' => '', 'enlace' => $notice->link ? $this->url($notice->link) : ''], $notice->org_id) : ['subject' => $notice->title, 'lines' => [self::KINDS[$notice->kind][0] ?? 'Aviso']];
            $this->mailer->send($user->email, $t['subject'] ?: $notice->title, $notice->title, $t['lines'], $notice->link ? 'Ver en el sistema' : null, $notice->link ? $this->url($notice->link) : null);
        });
        $notice->forceFill(['emailed_at' => now()])->save();
    }

    /**
     * Resumen diario: los avisos no urgentes de cada persona que todavía no fueron por correo.
     *
     * @return int correos enviados
     */
    public function digest(string $orgId): int
    {
        $count = 0;
        Notice::where('org_id', $orgId)->where('urgent', false)->whereNull('emailed_at')->where('email_skipped', false)->where('created_at', '>=', now()->subDays(2))
            ->orderBy('id')->get()->groupBy('user_id')->each(function (Collection $notices, int $userId) use ($orgId, &$count): void {
                $user = User::find($userId);
                $wanted = $notices->filter(fn (Notice $n) => $user && $this->wantsEmail($userId, $orgId, $n->kind));
                Notice::whereIn('id', $notices->diff($wanted)->pluck('id'))->update(['email_skipped' => true]);
                if ($wanted->isEmpty()) {
                    return;
                }
                try {
                    $lines = $wanted->take(20)->map(fn (Notice $n) => '• '.$n->title)->values()->all();
                    if ($wanted->count() > 20) {
                        $lines[] = 'Y '.($wanted->count() - 20).' más en la campana.';
                    }
                    $t = Templates::render('resumen', ['nombre' => $user->name, 'lista' => '', 'enlace' => $this->url('/notificaciones')], $orgId);
                    $intro = array_values(array_filter($t['lines'], 'strlen'));
                    $this->context->runForOrg($orgId, fn () => $this->mailer->send($user->email, $t['subject'], 'Avisos de las últimas horas', [...$intro, ...$lines], 'Ver avisos', $this->url('/notificaciones')));
                    Notice::whereIn('id', $wanted->pluck('id'))->update(['emailed_at' => now()]);
                    $count++;
                } catch (Throwable $e) {
                    report($e);
                }
            });

        return $count;
    }

    public function wantsEmail(int $userId, string $orgId, string $kind): bool
    {
        if (! (self::KINDS[$kind][1] ?? true)) {
            return true;
        }
        $off = NoticePref::withoutGlobalScopes()->where('org_id', $orgId)->where('user_id', $userId)->value('email_off');
        $off = is_string($off) ? json_decode($off, true) : (array) $off;

        return ! in_array($kind, $off ?? [], true);
    }

    /**
     * Líderes del proyecto (rol de proyecto «Líder» y el líder indicado) más una persona opcional.
     *
     * @return list<int>
     */
    public function projectLeads(Project $project, ?int $plus = null): array
    {
        $ids = ProjectMember::where('project_id', $project->id)->whereHas('role', fn ($q) => $q->where('key', 'lider'))->pluck('user_id')->all();

        return array_values(array_unique(array_filter([...$ids, $project->lead_id, $plus])));
    }

    /**
     * Quienes ven todos los proyectos para revisar entregas (Área de revisión), sin el Administrador.
     *
     * @return list<int>
     */
    public function reviewers(string $orgId): array
    {
        $roleIds = RolePermission::withoutGlobalScopes()->where('org_id', $orgId)->where('permission', 'projects_all')->pluck('role_id');

        return Membership::withoutGlobalScopes()->where('org_id', $orgId)->where('status', 'activa')->whereIn('role_id', $roleIds)
            ->whereHas('role', fn ($q) => $q->withoutGlobalScopes()->where('key', '!=', 'admin'))->pluck('user_id')->all();
    }

    private function url(string $link): string
    {
        return rtrim((string) config('app.frontend_url'), '/').$link;
    }
}

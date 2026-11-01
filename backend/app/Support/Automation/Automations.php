<?php

namespace App\Support\Automation;

use App\Models\AutomationRule;
use App\Models\Finding;
use App\Models\Issue;
use App\Models\Label;
use App\Models\Project;
use App\Models\ProjectMember;
use App\Models\User;
use App\Models\WorkflowState;
use App\Support\Delivery\Findings;
use App\Support\Notify\Notifier;
use App\Support\Projects\Activities;
use App\Support\Projects\IssueService;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Reglas «cuando pasa esto → haz aquello» de cada proyecto (S7b-1).
 * Disparadores y acciones son fijos (no hay código libre). Las acciones respetan las reglas del flujo:
 * si una regla del flujo no deja mover la incidencia, la acción no se hace y queda anotado.
 * Anti-bucle: una regla puede disparar a otra, pero la cadena se corta en 3 niveles.
 */
class Automations
{
    public const TRIGGERS = [
        'issue_created' => 'Se crea una incidencia',
        'issue_status' => 'Una incidencia cambia de estado',
        'finding_critical' => 'Llega un hallazgo crítico',
        'issue_due_tomorrow' => 'Una incidencia vence mañana',
    ];

    public const ACTIONS = [
        'assign' => 'Asignar a',
        'assign_lead' => 'Asignar al líder del proyecto',
        'move' => 'Mover al estado',
        'label' => 'Poner la etiqueta',
        'notify' => 'Avisar a',
        'create_issue' => 'Crear incidencia desde el hallazgo',
        'close_subtasks' => 'Cerrar sus subtareas',
    ];

    public const MAX_RULES = 20;

    public const MAX_DEPTH = 3;

    private static int $depth = 0;

    public function __construct(private readonly IssueService $issues, private readonly Notifier $notifier, private readonly Findings $findings) {}

    /**
     * @param  array{issue?: Issue, finding?: Finding, actor?: User|null}  $ctx
     */
    public function fire(Project $project, string $trigger, array $ctx): void
    {
        if (self::$depth >= self::MAX_DEPTH || $project->isArchived()) {
            return;
        }
        $rules = AutomationRule::where('project_id', $project->id)->where('trigger', $trigger)->where('active', true)->orderBy('id')->get();
        if ($rules->isEmpty()) {
            return;
        }
        self::$depth++;
        try {
            foreach ($rules as $rule) {
                if (! $this->matches($rule, $ctx)) {
                    continue;
                }
                $done = [];
                $error = null;
                foreach ($rule->actions as $action) {
                    try {
                        $done[] = $this->run($project, $rule, $action, $ctx);
                    } catch (ValidationException $e) {
                        $error = collect($e->errors())->flatten()->first();
                    } catch (Throwable $e) {
                        report($e);
                        $error = 'No se pudo completar una acción.';
                    }
                }
                $rule->forceFill(['runs' => $rule->runs + 1, 'last_run_at' => now(), 'last_error' => $error ? Str::limit($error, 250) : null])->save();
                $what = implode(', ', array_filter($done));
                Activities::log($project, $ctx['issue'] ?? null, 'automation.run', "Regla «{$rule->name}»".($what ? ": {$what}" : '').($error ? " (no se pudo: {$error})" : ''));
            }
        } finally {
            self::$depth--;
        }
    }

    private function matches(AutomationRule $rule, array $ctx): bool
    {
        $c = $rule->conditions ?? [];
        $issue = $ctx['issue'] ?? null;
        if ($issue) {
            if (! empty($c['type_id']) && (int) $c['type_id'] !== $issue->type_id) {
                return false;
            }
            if (! empty($c['priority']) && $c['priority'] !== $issue->priority) {
                return false;
            }
            if (! empty($c['status_id']) && (int) $c['status_id'] !== $issue->status_id) {
                return false;
            }
        }

        return true;
    }

    private function run(Project $project, AutomationRule $rule, array $action, array $ctx): ?string
    {
        /** @var Issue|null $issue */
        $issue = $ctx['issue'] ?? null;
        $actor = $this->actor($project, $rule);
        $issue?->setRelation('project', $project);

        switch ($action['type']) {
            case 'assign':
            case 'assign_lead':
                $userId = $action['type'] === 'assign_lead' ? $project->lead_id : (int) ($action['user_id'] ?? 0);
                if (! $issue || ! $userId || ! ProjectMember::where('project_id', $project->id)->where('user_id', $userId)->exists()) {
                    return null;
                }
                $this->issues->update($issue, ['assignee_id' => $userId], $actor);

                return 'asignó '.$issue->key().' a '.User::find($userId)?->name;
            case 'move':
                $state = WorkflowState::where('project_id', $project->id)->find((int) ($action['status_id'] ?? 0));
                if (! $issue || ! $state || $issue->status_id === $state->id) {
                    return null;
                }
                $this->issues->update($issue, ['status_id' => $state->id], $actor); // respeta las reglas del flujo

                return "movió {$issue->key()} a «{$state->name}»";
            case 'label':
                $label = Label::where('project_id', $project->id)->find((int) ($action['label_id'] ?? 0));
                if (! $issue || ! $label) {
                    return null;
                }
                $ids = $issue->labels()->pluck('labels.id')->push($label->id)->unique()->values()->all();
                $this->issues->update($issue, ['label_ids' => $ids], $actor);

                return "puso la etiqueta «{$label->name}»";
            case 'notify':
                $ids = ($action['to'] ?? 'lead') === 'lead' ? $this->notifier->projectLeads($project) : array_filter([(int) ($action['user_id'] ?? 0)]);
                $subject = $issue ? $issue->key().' · '.$issue->title : (isset($ctx['finding']) ? 'Hallazgo #'.$ctx['finding']->id.': '.$ctx['finding']->title : $project->name);
                $link = $issue ? "/proyectos/{$project->key}/incidencias/{$issue->number}" : (isset($ctx['finding']) ? "/proyectos/{$project->key}/seguridad/hallazgos/{$ctx['finding']->id}" : null);
                $this->notifier->send($ids, 'automation', "«{$rule->name}»: {$subject}", $link, $project, false, 'rule:'.$rule->id.':'.($issue?->id ?? ($ctx['finding']->id ?? 0)).':'.now()->format('YmdHi'));

                return 'avisó';
            case 'create_issue':
                $finding = $ctx['finding'] ?? null;
                if (! $finding || $finding->issue_id) {
                    return null;
                }
                $finding->setRelation('project', $project);
                $created = $this->findings->createIssue($finding, $actor);

                return "creó {$created->key()} desde el hallazgo #{$finding->id}";
            case 'close_subtasks':
                if (! $issue) {
                    return null;
                }
                $done = WorkflowState::where('project_id', $project->id)->where('category', 'terminado')->orderBy('position')->first();
                $n = 0;
                foreach (Issue::where('parent_id', $issue->id)->whereHas('status', fn ($q) => $q->where('category', '!=', 'terminado'))->get() as $sub) {
                    $sub->setRelation('project', $project);
                    $this->issues->update($sub, ['status_id' => $done->id], $actor);
                    $n++;
                }

                return $n ? "cerró {$n} subtareas" : null;
        }

        return null;
    }

    /** Las reglas actúan en nombre de quien las creó (o del líder): así se respetan los permisos del flujo. */
    private function actor(Project $project, AutomationRule $rule): User
    {
        return User::find($rule->created_by) ?? User::find($project->lead_id) ?? throw ValidationException::withMessages(['rule' => 'La regla no tiene responsable.']);
    }
}

<?php

namespace App\Support\Notify;

use App\Models\Issue;
use App\Models\IssueFollower;
use App\Models\ProjectMember;
use App\Models\User;
use App\Support\Automation\Automations;
use App\Support\Projects\ProjectAccess;

/**
 * Lo que pasa después de crear o cambiar una incidencia (S7b-2): aviso a quien se la asignan,
 * avisos a quienes la siguen, menciones con @ en comentarios y las reglas de automatización.
 * Quien hizo el cambio no recibe aviso de su propio cambio.
 */
class IssueEvents
{
    /** Formato de una mención en el texto: @[Nombre](user:12) — el frontend la inserta al elegir a la persona. */
    public const MENTION = '/@\[([^\]]{1,80})\]\(user:(\d+)\)/u';

    public function __construct(private readonly Notifier $notifier, private readonly ProjectAccess $access) {}

    public static function follow(Issue $issue, ?int $userId): void
    {
        if ($userId) {
            $row = IssueFollower::firstOrNew(['issue_id' => $issue->id, 'user_id' => $userId]);
            $row->org_id = $issue->org_id;
            $row->save();
        }
    }

    public function created(Issue $issue, ?User $actor): void
    {
        self::follow($issue, $issue->reporter_id);
        self::follow($issue, $issue->assignee_id);
        if ($issue->assignee_id && $issue->assignee_id !== $actor?->id) {
            $this->assigned($issue);
        }
        app(Automations::class)->fire($issue->project, 'issue_created', ['issue' => $issue, 'actor' => $actor]);
    }

    /** @param  list<string>  $changed  campos que cambiaron */
    public function updated(Issue $issue, ?User $actor, array $changed, ?string $statusName): void
    {
        if (in_array('assignee_id', $changed, true) && $issue->assignee_id) {
            self::follow($issue, $issue->assignee_id);
            if ($issue->assignee_id !== $actor?->id) {
                $this->assigned($issue);
            }
        }
        if (in_array('status_id', $changed, true)) {
            $this->toFollowers($issue, $actor, "{$issue->key()} pasó a «{$statusName}»", 'issue_status:'.$issue->status_id);
            app(Automations::class)->fire($issue->project, 'issue_status', ['issue' => $issue, 'actor' => $actor]);
        }
    }

    public function commented(Issue $issue, User $actor, string $body): void
    {
        self::follow($issue, $actor->id);
        $mentioned = $this->mentions($issue, $body, $actor);
        $this->toFollowers($issue, $actor, "{$actor->name} comentó en {$issue->key()}", 'comment:'.now()->format('YmdHis'), $mentioned);
    }

    /** @return list<int> personas mencionadas a las que se avisó */
    public function mentions(Issue $issue, string $body, User $actor): array
    {
        preg_match_all(self::MENTION, $body, $m);
        $ids = array_values(array_unique(array_map('intval', $m[2] ?? [])));
        $ok = [];
        foreach (User::whereIn('id', $ids)->get() as $user) {
            // Solo se avisa a quien puede ver el proyecto: una mención no abre acceso.
            if ($user->id === $actor->id || ! $this->access->can($user, $issue->project, 'view')) {
                continue;
            }
            self::follow($issue, $user->id);
            $this->notifier->send([$user->id], 'mention', "{$actor->name} te mencionó en {$issue->key()}", $this->link($issue), $issue->project, false, "mention:{$issue->id}:{$user->id}:".now()->format('YmdHis'));
            $ok[] = $user->id;
        }

        return $ok;
    }

    private function assigned(Issue $issue): void
    {
        $this->notifier->send([$issue->assignee_id], 'issue_assigned', "Te asignaron {$issue->key()}: {$issue->title}", $this->link($issue), $issue->project, false, "assigned:{$issue->id}:{$issue->assignee_id}:".now()->format('YmdHis'));
    }

    /** @param  list<int>  $skip */
    private function toFollowers(Issue $issue, ?User $actor, string $title, string $key, array $skip = []): void
    {
        $members = ProjectMember::where('project_id', $issue->project_id)->pluck('user_id');
        $ids = IssueFollower::where('issue_id', $issue->id)->pluck('user_id')
            ->reject(fn ($id) => $id === $actor?->id || in_array($id, $skip, true))
            ->filter(fn ($id) => $members->contains($id) || $this->access->can(User::find($id), $issue->project, 'view'))
            ->values()->all();
        if ($ids) {
            $this->notifier->send($ids, 'issue_followed', $title, $this->link($issue), $issue->project, false, "follow:{$issue->id}:{$key}");
        }
    }

    private function link(Issue $issue): string
    {
        return "/proyectos/{$issue->project->key}/incidencias/{$issue->number}";
    }
}

<?php

namespace App\Support\Projects;

use App\Models\Project;
use App\Models\ProjectMember;
use App\Models\User;
use App\Support\Auth\Access;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Qué puede hacer una persona dentro de un proyecto:
 *  - el Administrador de la organización: todo;
 *  - quien ve todos los proyectos (Área de revisión): ver, comentar, exportar, ver el código y la seguridad, y aprobar puertas del ciclo;
 *    con «Aceptar riesgos / Forzar entregas en todos los proyectos» (S5), además esos dos permisos en cada proyecto;
 *  - un integrante: los permisos de su rol de proyecto;
 *  - cualquiera de la organización, si el proyecto es visible para la organización: solo ver;
 *  - con visibilidad «Equipo» (S7a), los integrantes de los equipos vinculados: solo ver.
 * Un proyecto archivado es de solo lectura (salvo para quien lo administra, que puede reactivarlo).
 */
class ProjectAccess
{
    private const READ_ONLY = ['view', 'export', 'manage', 'code_view', 'sec_view'];

    /** @var array<string, list<string>> */
    private array $cache = [];

    public function __construct(private readonly Access $access) {}

    /** @return list<string> */
    public function permissions(User $user, Project $project): array
    {
        $cacheKey = $user->id.':'.$project->id.':'.$project->status.':'.$project->visibility;
        if (isset($this->cache[$cacheKey])) {
            return $this->cache[$cacheKey];
        }

        $orgPerms = $this->access->orgPermissions($user);
        $member = $this->member($user, $project);

        $perms = match (true) {
            $this->access->isOrgAdmin($user) => array_keys(config('permissions.permissions.project')),
            $member !== null => $member->role->permissionKeys(),
            default => [],
        };

        if (in_array('projects_all', $orgPerms, true)) {
            $perms = array_merge($perms, ['view', 'comment', 'export', 'code_view', 'sec_view']);
            if (in_array('risk_accept_all', $orgPerms, true)) {
                $perms[] = 'sec_accept';
            }
            if (in_array('delivery_force_all', $orgPerms, true)) {
                $perms[] = 'delivery_force';
            }
            // S28 (D-16): el Director técnico dirige las entregas de todos los proyectos que ve.
            if (in_array('delivery_lead_all', $orgPerms, true)) {
                array_push($perms, 'delivery_policy', 'delivery_approve', 'delivery_exception', 'delivery_exception_critical', 'pentest_prep');
            }
        }
        if ($project->visibility === 'organizacion' && $this->access->membership($user) !== null) {
            $perms[] = 'view';
        }
        if ($project->visibility === 'equipo' && $this->inLinkedTeam($user, $project)) {
            $perms[] = 'view';
        }

        $perms = array_values(array_unique($perms));
        if (! in_array('view', $perms, true)) {
            $perms = [];
        }
        if ($project->isArchived()) {
            $perms = array_values(array_intersect($perms, self::READ_ONLY));
        }

        return $this->cache[$cacheKey] = $perms;
    }

    public function can(User $user, Project $project, string $permission): bool
    {
        return in_array($permission, $this->permissions($user, $project), true);
    }

    /** Aprobar puertas y avanzar fases del ciclo de vida: quien tiene «Aprobar» y el Área de revisión. */
    public function canApproveGates(User $user, Project $project): bool
    {
        if ($project->isArchived()) {
            return false;
        }

        return $this->can($user, $project, 'approve') || in_array('projects_all', $this->access->orgPermissions($user), true);
    }

    public function member(User $user, Project $project): ?ProjectMember
    {
        return ProjectMember::with('role.permissions')->where('project_id', $project->id)->where('user_id', $user->id)->first();
    }

    /** Clave del rol de proyecto de la persona (o null si no es integrante). */
    public function roleKey(User $user, Project $project): ?string
    {
        return $this->member($user, $project)?->role?->key;
    }

    /** Proyectos que la persona puede ver en la organización actual. */
    public function visibleQuery(User $user): Builder
    {
        $query = Project::query();
        $orgPerms = $this->access->orgPermissions($user);

        if ($this->access->isOrgAdmin($user) || in_array('projects_all', $orgPerms, true)) {
            return $query;
        }

        return $query->where(fn (Builder $q) => $q
            ->where('visibility', 'organizacion')
            ->orWhereIn('id', ProjectMember::where('user_id', $user->id)->select('project_id'))
            ->orWhere(fn (Builder $t) => $t->where('visibility', 'equipo')->whereIn('id', DB::table('project_teams')->whereIn('team_id', DB::table('team_members')->where('user_id', $user->id)->select('team_id'))->select('project_id'))));
    }

    private function inLinkedTeam(User $user, Project $project): bool
    {
        return DB::table('project_teams')->where('project_id', $project->id)
            ->whereIn('team_id', DB::table('team_members')->where('user_id', $user->id)->select('team_id'))->exists();
    }
}

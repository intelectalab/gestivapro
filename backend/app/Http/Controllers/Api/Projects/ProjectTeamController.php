<?php

namespace App\Http\Controllers\Api\Projects;

use App\Models\Membership;
use App\Models\Project;
use App\Models\ProjectMember;
use App\Models\Role;
use App\Models\Team;
use App\Support\Audit\AuditLogger;
use App\Support\Projects\Activities;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Proyecto · equipos vinculados (S7a-5): invitar a todo un equipo con un rol de proyecto y elegir qué
 * equipos ven el proyecto cuando su visibilidad es «Equipo» (solo ver). Requiere «Administrar».
 */
class ProjectTeamController extends ProjectBaseController
{
    public function index(Project $project): JsonResponse
    {
        $this->authorizeProject($project, 'manage');

        return response()->json(['data' => [
            'linked' => DB::table('project_teams')->where('project_id', $project->id)->pluck('team_id'),
            'teams' => Team::orderBy('name')->get(['id', 'name']),
            'visibility' => $project->visibility,
        ]]);
    }

    /** Equipos que ven el proyecto con visibilidad «Equipo». */
    public function link(Request $request, Project $project, AuditLogger $audit): JsonResponse
    {
        $this->authorizeChange($project, 'manage');
        $data = $request->validate(['team_ids' => ['present', 'array', 'max:50'], 'team_ids.*' => ['integer']]);
        $ids = Team::whereIn('id', $data['team_ids'])->pluck('id');
        DB::table('project_teams')->where('project_id', $project->id)->whereNotIn('team_id', $ids)->delete();
        foreach ($ids as $id) {
            DB::table('project_teams')->insertOrIgnore(['org_id' => $project->org_id, 'project_id' => $project->id, 'team_id' => $id]);
        }
        $audit->record('project.teams', "Cambió los equipos que ven el proyecto {$project->key}", $project, null, ['equipos' => $ids->all()]);

        return response()->json(['message' => 'Equipos guardados.']);
    }

    /** Agrega a todos los integrantes de un equipo con el mismo rol de proyecto (los que ya estaban, no cambian). */
    public function invite(Request $request, Project $project, AuditLogger $audit): JsonResponse
    {
        $this->authorizeChange($project, 'manage');
        $data = $request->validate(['team_id' => ['required', 'integer'], 'role_id' => ['required', 'integer']]);
        $team = Team::find($data['team_id']);
        $role = Role::where('scope', 'project')->find($data['role_id']);
        if (! $team || ! $role) {
            return response()->json(['message' => 'Elige un equipo y un rol de proyecto válidos.'], 422);
        }
        $active = Membership::where('status', 'activa')->pluck('user_id');
        $userIds = DB::table('team_members')->where('team_id', $team->id)->pluck('user_id')->intersect($active);
        $existing = ProjectMember::where('project_id', $project->id)->pluck('user_id');
        $added = 0;
        foreach ($userIds->diff($existing) as $userId) {
            ProjectMember::create(['project_id' => $project->id, 'user_id' => $userId, 'role_id' => $role->id, 'added_by' => $request->user()->id]);
            $added++;
        }
        Activities::log($project, null, 'member.add', "Agregó al equipo «{$team->name}» ({$added} personas) como {$role->name}");
        $audit->record('project.member_add', "Agregó al equipo «{$team->name}» al proyecto {$project->key} como {$role->name}", $project);

        return response()->json(['message' => $added ? "Se agregaron {$added} personas del equipo «{$team->name}»." : 'Todas las personas del equipo ya estaban en el proyecto.']);
    }
}

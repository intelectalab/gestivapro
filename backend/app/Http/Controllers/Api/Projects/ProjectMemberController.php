<?php

namespace App\Http\Controllers\Api\Projects;

use App\Models\Membership;
use App\Models\Project;
use App\Models\ProjectMember;
use App\Models\Role;
use App\Models\User;
use App\Support\Audit\AuditLogger;
use App\Support\Organizations\Invitations;
use App\Support\Projects\Activities;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Proyecto · Equipo: integrantes, su rol de proyecto e invitaciones. */
class ProjectMemberController extends ProjectBaseController
{
    public function index(Project $project): JsonResponse
    {
        $this->authorizeProject($project);
        $members = ProjectMember::withoutPlatformAdmins()->with(['user:id,name,email', 'role:id,key,name'])->where('project_id', $project->id)->orderBy('created_at')->get();

        return response()->json(['data' => [
            'members' => $members->map(fn (ProjectMember $m) => ['id' => $m->id, 'user_id' => $m->user_id, 'name' => $m->user->name, 'email' => $m->user->email, 'role' => $m->role->only(['id', 'key', 'name']), 'since' => $m->created_at?->toIso8601String(), 'is_lead' => $m->user_id === $project->lead_id])->values(),
            'roles' => Role::where('scope', 'project')->orderBy('id')->get(['id', 'key', 'name']),
        ]]);
    }

    /**
     * Agrega a alguien de la organización o, si el correo no está en la organización, le envía la
     * invitación (como Usuario) y al aceptarla queda en el proyecto con el rol elegido.
     */
    public function store(Request $request, Project $project, Invitations $invitations, AuditLogger $audit): JsonResponse
    {
        $this->authorizeProject($project, 'manage');
        $data = $request->validate(['email' => ['required', 'email', 'max:255'], 'role_id' => ['required', 'integer']]);
        $role = Role::where('scope', 'project')->findOrFail($data['role_id']);
        $email = strtolower(trim($data['email']));

        $user = User::where('email', $email)->first();
        $inOrg = $user && Membership::where('user_id', $user->id)->where('status', 'activa')->exists();

        if ($inOrg) {
            if (ProjectMember::where('project_id', $project->id)->where('user_id', $user->id)->exists()) {
                return response()->json(['message' => 'Esa persona ya está en el proyecto.', 'errors' => ['email' => ['Esa persona ya está en el proyecto.']]], 422);
            }
            ProjectMember::create(['project_id' => $project->id, 'user_id' => $user->id, 'role_id' => $role->id, 'added_by' => $request->user()->id]);
            Activities::log($project, null, 'member.add', "Agregó a {$user->name} como {$role->name}");
            $audit->record('project.member_add', "Agregó a {$user->name} al proyecto {$project->key} como {$role->name}", $project);

            return response()->json(['message' => "{$user->name} ya es parte del proyecto."], 201);
        }

        $orgRole = Role::where('scope', 'org')->where('key', 'usuario')->firstOrFail();
        $invitation = $invitations->invite($email, $orgRole, $request->user());
        $invitation->forceFill(['project_id' => $project->id, 'project_role_id' => $role->id])->save();
        Activities::log($project, null, 'member.invite', "Invitó a {$email} como {$role->name}");

        return response()->json(['message' => "Le enviamos la invitación a {$email}. Al aceptarla quedará en el proyecto."], 201);
    }

    public function update(Request $request, Project $project, int $member, AuditLogger $audit): JsonResponse
    {
        $this->authorizeProject($project, 'manage');
        $model = ProjectMember::with('user', 'role')->where('project_id', $project->id)->findOrFail($member);
        $data = $request->validate(['role_id' => ['required', 'integer']]);
        $role = Role::where('scope', 'project')->findOrFail($data['role_id']);

        if ($model->user_id === $project->lead_id && $role->key !== 'lider') {
            return response()->json(['message' => 'Es el líder del proyecto. Elige otro líder en Configuración antes de cambiarle el rol.'], 422);
        }

        $before = $model->role->name;
        $model->update(['role_id' => $role->id]);
        Activities::log($project, null, 'member.role', "Cambió el rol de {$model->user->name}: {$before} → {$role->name}");
        $audit->record('project.member_role', "Cambió el rol de {$model->user->name} en {$project->key}", $model, ['rol' => $before], ['rol' => $role->name]);

        return response()->json(['message' => 'Rol cambiado.']);
    }

    public function destroy(Project $project, int $member, AuditLogger $audit): JsonResponse
    {
        $this->authorizeProject($project, 'manage');
        $model = ProjectMember::with('user')->where('project_id', $project->id)->findOrFail($member);

        if ($model->user_id === $project->lead_id) {
            return response()->json(['message' => 'No se puede quitar al líder del proyecto.'], 422);
        }

        $model->delete();
        Activities::log($project, null, 'member.remove', "Quitó a {$model->user->name} del proyecto");
        $audit->record('project.member_remove', "Quitó a {$model->user->name} del proyecto {$project->key}", $model);

        return response()->json(['message' => 'Quitado del proyecto. Sus incidencias conservan el historial.']);
    }
}

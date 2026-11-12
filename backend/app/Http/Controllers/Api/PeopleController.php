<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Activity;
use App\Models\Finding;
use App\Models\Issue;
use App\Models\Membership;
use App\Models\Project;
use App\Models\ProjectMember;
use App\Models\RepoCommit;
use App\Models\Team;
use App\Models\User;
use App\Support\Audit\AuditLogger;
use App\Support\Auth\Access;
use App\Support\Planning\Planning;
use App\Support\Projects\ProjectAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Personas y equipos (S7a-5):
 *  - ficha de la persona: nombre y proyectos que comparte con quien mira; tareas, hallazgos y actividad
 *    solo de los proyectos que quien mira puede ver; «Permisos» solo para el Administrador;
 *  - equipos de la organización (los administran el Administrador y el Líder de proyectos): sirven para
 *    invitar a todo el equipo a un proyecto y para la visibilidad de proyecto «Equipo».
 */
class PeopleController extends Controller
{
    public function __construct(private readonly ProjectAccess $projects, private readonly Access $access, private readonly Planning $planning, private readonly AuditLogger $audit) {}

    public function show(Request $request, int $user): JsonResponse
    {
        $viewer = $request->user();
        $membership = Membership::with('role:id,name', 'user:id,name,email,is_platform_admin')->where('user_id', $user)->where('status', 'activa')->first();
        // La ficha de un superadministrador solo la ve él mismo.
        if (! $membership || ($membership->user?->is_platform_admin && $user !== $viewer->id)) {
            return response()->json(['message' => 'No encontramos a esa persona en la organización.'], 404);
        }
        $person = $membership->user;
        $visible = $this->projects->visibleQuery($viewer)->get()->keyBy('id');
        $memberOf = ProjectMember::with('role:id,name')->where('user_id', $user)->get()->keyBy('project_id');
        $shared = $visible->filter(fn (Project $p) => $memberOf->has($p->id));
        $isAdmin = $this->access->isOrgAdmin($viewer);
        $self = $viewer->id === $user;
        $secIds = $shared->filter(fn (Project $p) => $this->projects->can($viewer, $p, 'sec_view'))->keys();

        $tasks = Issue::with(['status:id,name,category'])->whereIn('project_id', $shared->keys())->where('assignee_id', $user)
            ->whereHas('status', fn ($q) => $q->where('category', '!=', 'terminado'))->orderByRaw("case priority when 'critica' then 0 when 'alta' then 1 when 'media' then 2 else 3 end")->limit(100)->get();
        $load = collect($this->planning->weekLoad($shared->values(), today()->startOfWeek()))->firstWhere('user_id', $user);

        return response()->json(['data' => [
            'id' => $person->id,
            'name' => $person->name,
            'email' => $isAdmin || $self ? $person->email : null,
            'role' => $membership->role?->name,
            'github_login' => $membership->github_login,
            'github_verified' => $membership->github_verified_at !== null,
            'teams' => Team::whereIn('id', DB::table('team_members')->where('user_id', $user)->select('team_id'))->orderBy('name')->get(['id', 'name']),
            'metrics' => [
                'open_issues' => $tasks->count(),
                'load' => $load ? ['assigned' => $load['assigned'], 'capacity' => $load['capacity']] : null,
                'findings' => $secIds->isEmpty() ? null : Finding::whereIn('project_id', $secIds)->where('assignee_id', $user)->whereIn('status', Finding::OPEN)->count(),
            ],
            'tasks' => $tasks->map(fn (Issue $i) => ['key' => $shared[$i->project_id]->key.'-'.$i->number, 'project' => $shared[$i->project_id]->key, 'number' => $i->number, 'title' => $i->title, 'priority' => $i->priority, 'status' => $i->status?->name])->values(),
            'projects' => $shared->map(fn (Project $p) => ['key' => $p->key, 'name' => $p->name, 'role' => $memberOf[$p->id]->role?->name, 'since' => $memberOf[$p->id]->created_at?->toDateString()])->values(),
            'activity' => Activity::where('user_id', $user)->whereIn('project_id', $shared->keys())->orderByDesc('id')->limit(30)->get()->map(fn (Activity $a) => ['at' => $a->created_at?->toIso8601String(), 'project' => $shared->get($a->project_id)?->key, 'summary' => $a->summary])->values(),
            'commits' => $membership->github_login ? RepoCommit::with('repository:id,project_id')->where('author_login', $membership->github_login)->orderByDesc('committed_at')->limit(10)->get()
                ->filter(fn ($c) => $shared->has($c->repository?->project_id) && $this->projects->can($viewer, $shared[$c->repository->project_id], 'code_view'))
                ->map(fn ($c) => ['sha' => substr($c->sha, 0, 7), 'message' => $c->message, 'at' => $c->committed_at?->toIso8601String(), 'project' => $shared[$c->repository->project_id]->key])->values() : [],
            'permissions' => $isAdmin ? $this->permissionMatrix($user, $memberOf, $visible) : null,
            'can_edit_github' => $isAdmin || $self,
        ]]);
    }

    public function updateGithub(Request $request, int $user): JsonResponse
    {
        if (! $this->access->isOrgAdmin($request->user()) && $request->user()->id !== $user) {
            return response()->json(['message' => 'Solo la persona o el Administrador pueden cambiar su usuario de GitHub.'], 403);
        }
        $data = $request->validate(['github_login' => ['nullable', 'string', 'max:39', 'regex:/^[A-Za-z0-9](?:[A-Za-z0-9-]{0,38})$/']], ['github_login.regex' => 'Un usuario de GitHub lleva letras, números y guiones.']);
        $membership = Membership::where('user_id', $user)->first();
        if (! $membership) {
            return response()->json(['message' => 'No encontramos a esa persona en la organización.'], 404);
        }
        // S28-4: la cuenta queda confirmada solo si la anota el Administrador; si la cambia la propia persona,
        // queda sin confirmar (y así no puede aprobar expedientes hasta que el Administrador la confirme).
        $admin = $this->access->isOrgAdmin($request->user());
        $changed = $membership->github_login !== ($data['github_login'] ?: null);
        $membership->forceFill([
            'github_login' => $data['github_login'] ?: null,
            'github_verified_at' => $data['github_login'] && $admin ? now() : ($changed ? null : $membership->github_verified_at),
            'github_verified_by' => $data['github_login'] && $admin ? $request->user()->id : ($changed ? null : $membership->github_verified_by),
        ])->save();

        return response()->json(['message' => $data['github_login'] && $admin ? 'Usuario de GitHub guardado y confirmado.' : ($data['github_login'] ? 'Usuario de GitHub guardado. Queda sin confirmar hasta que lo revise el Administrador.' : 'Usuario de GitHub quitado.')]);
    }

    // ---------- Equipos ----------

    public function teams(Request $request): JsonResponse
    {
        $members = DB::table('team_members')->get()->groupBy('team_id');
        $links = DB::table('project_teams')->get()->groupBy('team_id');
        $visible = $this->projects->visibleQuery($request->user())->get()->keyBy('id');
        $names = User::withoutPlatformAdmins()->whereIn('id', $members->flatten()->pluck('user_id')->unique())->get(['id', 'name'])->pluck('name', 'id');

        return response()->json(['data' => [
            'teams' => Team::orderBy('name')->get()->map(fn (Team $t) => [
                'id' => $t->id,
                'name' => $t->name,
                'description' => $t->description,
                'members' => ($members[$t->id] ?? collect())->filter(fn ($m) => $names->has($m->user_id))->map(fn ($m) => ['id' => $m->user_id, 'name' => $names[$m->user_id]])->sortBy('name')->values(),
                'projects' => ($links[$t->id] ?? collect())->filter(fn ($l) => $visible->has($l->project_id))->map(fn ($l) => ['key' => $visible[$l->project_id]->key, 'name' => $visible[$l->project_id]->name])->values(),
            ])->values(),
            'people' => Planning::people(),
            'can_manage' => $this->canManage($request->user()),
        ]]);
    }

    public function storeTeam(Request $request): JsonResponse
    {
        $this->authorizeManage($request);
        $data = $this->teamData($request);
        $team = Team::create(['name' => $data['name'], 'description' => $data['description'] ?? null, 'created_by' => $request->user()->id]);
        $this->syncMembers($team, $data['member_ids'] ?? []);
        $this->audit->record('team.create', "Creó el equipo «{$team->name}»", $team);

        return response()->json(['data' => ['id' => $team->id], 'message' => 'Equipo creado.'], 201);
    }

    public function updateTeam(Request $request, int $team): JsonResponse
    {
        $this->authorizeManage($request);
        $model = Team::findOrFail($team);
        $data = $this->teamData($request);
        $model->update(['name' => $data['name'], 'description' => $data['description'] ?? null]);
        $this->syncMembers($model, $data['member_ids'] ?? []);
        $this->audit->record('team.update', "Cambió el equipo «{$model->name}»", $model);

        return response()->json(['message' => 'Equipo guardado.']);
    }

    public function destroyTeam(Request $request, int $team): JsonResponse
    {
        $this->authorizeManage($request);
        $model = Team::findOrFail($team);
        $model->delete();
        $this->audit->record('team.delete', "Quitó el equipo «{$model->name}»", $model);

        return response()->json(['message' => 'Equipo quitado. Sus integrantes siguen en sus proyectos.']);
    }

    private function syncMembers(Team $team, array $userIds): void
    {
        $valid = Membership::where('status', 'activa')->whereIn('user_id', $userIds)->pluck('user_id');
        DB::table('team_members')->where('team_id', $team->id)->whereNotIn('user_id', $valid)->delete();
        foreach ($valid as $id) {
            DB::table('team_members')->insertOrIgnore(['org_id' => $team->org_id, 'team_id' => $team->id, 'user_id' => $id]);
        }
    }

    /** @return array<int, array<string, mixed>> */
    private function permissionMatrix(int $userId, Collection $memberOf, Collection $visible): array
    {
        $user = User::find($userId);

        return $visible->filter(fn (Project $p) => $memberOf->has($p->id))->map(function (Project $p) use ($user) {
            $perms = $this->projects->permissions($user, $p);

            return ['key' => $p->key, 'name' => $p->name, 'view' => in_array('view', $perms, true), 'create' => in_array('create', $perms, true), 'edit_all' => in_array('edit_all', $perms, true), 'manage' => in_array('manage', $perms, true), 'sec_view' => in_array('sec_view', $perms, true)];
        })->values()->all();
    }

    private function canManage(User $user): bool
    {
        return $this->access->isOrgAdmin($user) || in_array('projects_create', $this->access->orgPermissions($user), true);
    }

    private function authorizeManage(Request $request): void
    {
        if (! $this->canManage($request->user())) {
            abort(response()->json(['message' => 'Los equipos los administran el Administrador y el Líder de proyectos.'], 403));
        }
    }

    /** @return array<string, mixed> */
    private function teamData(Request $request): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:120'],
            'description' => ['nullable', 'string', 'max:500'],
            'member_ids' => ['sometimes', 'array', 'max:200'],
            'member_ids.*' => ['integer'],
        ]);
    }
}

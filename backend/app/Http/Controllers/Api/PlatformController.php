<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\Plan;
use App\Models\Role;
use App\Models\User;
use App\Support\Audit\AuditLogger;
use App\Support\Auth\Sessions;
use App\Support\Organizations\Invitations;
use App\Support\Organizations\ProvisionOrganization;
use App\Support\Tenancy\OrgContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/** Plataforma (solo superadministrador): organizaciones y usuarios de toda la instalación. */
class PlatformController extends Controller
{
    public function __construct(private readonly AuditLogger $audit, private readonly OrgContext $context) {}

    public function organizations(): JsonResponse
    {
        $plans = Plan::pluck('name', 'key');
        $orgs = Organization::withCount(['memberships as users_count' => fn ($q) => $q->withoutGlobalScopes()->where('status', 'activa')->withoutPlatformAdmins()])
            ->orderByRaw("CASE kind WHEN 'interna' THEN 0 ELSE 1 END")->orderBy('name')->get()
            ->map(fn (Organization $o) => [
                'id' => $o->id, 'name' => $o->name, 'slug' => $o->slug, 'kind' => $o->kind, 'status' => $o->status, 'users' => $o->users_count, 'created_at' => $o->created_at?->toIso8601String(),
                // S14: plan y situación del cobro (la interna y las dedicadas no pagan).
                'plan' => $o->isBilled() ? ($plans[$o->plan_key ?: 'prueba'] ?? null) : 'Uso interno',
                'billing_state' => $o->billing_state, 'billing_label' => Organization::BILLING_STATES[$o->billing_state] ?? null,
                'trial_ends_on' => $o->trial_ends_on?->toDateString(), 'paid_until' => $o->paid_until?->toDateString(),
            ]);

        return response()->json(['data' => $orgs]);
    }

    public function storeOrganization(Request $request, ProvisionOrganization $provision, Invitations $invitations): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:150'],
            'slug' => ['nullable', 'string', 'max:63', 'regex:/^[a-z0-9][a-z0-9-]*$/', 'unique:organizations,slug'],
            'kind' => ['required', Rule::in(Organization::KINDS)],
            'admin_email' => ['required', 'email', 'max:255'],
        ], ['slug.regex' => 'El identificador solo puede tener minúsculas, números y guiones.', 'slug.unique' => 'Ese identificador ya está en uso.']);

        $slug = ($data['slug'] ?? null) ?: $this->uniqueSlug($data['name']);
        $org = $provision->handle(['slug' => $slug, 'name' => $data['name'], 'kind' => $data['kind']]); // SaaS: empieza su prueba (S14-2)
        $this->audit->record('platform.org_create', "Creó la organización {$org->name}", $org, null, ['tipo' => $org->kind]);

        $this->context->runForOrg($org->id, function () use ($invitations, $data, $request): void {
            $invitations->invite($data['admin_email'], Role::where('key', 'admin')->firstOrFail(), $request->user());
        });

        return response()->json(['data' => ['id' => $org->id], 'message' => "Organización creada. Enviamos la invitación a {$data['admin_email']}."], 201);
    }

    public function updateOrganization(Request $request, Organization $organization): JsonResponse
    {
        $data = $request->validate(['status' => ['required', Rule::in(['activa', 'suspendida'])]]);
        $before = $organization->status;
        $organization->update($data);
        $this->audit->record('platform.org_status', ($data['status'] === 'activa' ? 'Reactivó' : 'Suspendió')." la organización {$organization->name}", $organization, ['estado' => $before], ['estado' => $data['status']]);

        return response()->json(['message' => $data['status'] === 'activa' ? 'Organización reactivada.' : 'Organización suspendida: su gente ya no puede ingresar.']);
    }

    public function users(Request $request): JsonResponse
    {
        $q = trim((string) $request->query('q', ''));
        // Los superadministradores no se listan: ni los demás ni uno mismo.
        $users = User::withoutPlatformAdmins()->with(['memberships.organization:id,name', 'memberships.role:id,name'])
            ->when($q !== '', fn ($w) => $w->where(fn ($x) => $x->where('name', 'ilike', "%{$q}%")->orWhere('email', 'ilike', "%{$q}%")))
            ->orderBy('name')->limit(200)->get()
            ->map(fn (User $u) => [
                'id' => $u->id,
                'name' => $u->name,
                'email' => $u->email,
                'is_platform_admin' => $u->is_platform_admin,
                'status' => $u->status,
                'locked' => $u->isLocked(),
                'mfa' => $u->hasMfaEnabled(),
                'organizations' => $u->memberships->map(fn (Membership $m) => ['name' => $m->organization?->name, 'role' => $m->role?->name, 'status' => $m->status])->values(),
            ]);

        return response()->json(['data' => $users]);
    }

    public function updateUser(Request $request, User $user): JsonResponse
    {
        $data = $request->validate(['action' => ['required', Rule::in(['unlock', 'suspend', 'activate'])]]);

        if ($user->id === $request->user()->id && $data['action'] === 'suspend') {
            return response()->json(['message' => 'No puedes suspender tu propia cuenta.'], 422);
        }

        match ($data['action']) {
            'unlock' => $user->forceFill(['failed_logins' => 0, 'locked_until' => null])->save(),
            'suspend' => $user->forceFill(['status' => 'suspendido'])->save(),
            'activate' => $user->forceFill(['status' => 'activo'])->save(),
        };
        if ($data['action'] === 'suspend') {
            Sessions::closeAll($user->id);
        }
        if ($data['action'] === 'unlock') {
            RateLimiter::clear('login-lock|'.sha1($user->email));
        }

        $text = ['unlock' => 'Desbloqueó', 'suspend' => 'Suspendió', 'activate' => 'Reactivó'][$data['action']];
        $this->audit->record('platform.user_'.$data['action'], "{$text} la cuenta de {$user->name}", $user);

        return response()->json(['message' => 'Listo.']);
    }

    private function uniqueSlug(string $name): string
    {
        $base = Str::slug($name) ?: 'org';
        $slug = $base;
        for ($i = 2; Organization::withTrashed()->where('slug', $slug)->exists(); $i++) {
            $slug = $base.'-'.$i;
        }

        return substr($slug, 0, 63);
    }
}

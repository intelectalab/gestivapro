<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Invitation;
use App\Models\Membership;
use App\Models\Role;
use App\Support\Audit\AuditLogger;
use App\Support\Billing\PlanLimits;
use App\Support\Organizations\Invitations;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Configuración · Usuarios: personas de la organización, invitaciones, cambio de rol y suspensión.
 * Todo se busca dentro de la organización actual: un id de otra organización da «no encontrado».
 */
class OrgUsersController extends Controller
{
    public function __construct(private readonly AuditLogger $audit, private readonly Invitations $invitations) {}

    public function index(): JsonResponse
    {
        $members = Membership::withoutPlatformAdmins()->with(['user:id,name,email,last_login_at,locked_until', 'role:id,key,name'])->get()
            ->sortBy(fn (Membership $m) => mb_strtolower($m->user->name))
            ->map(fn (Membership $m) => [
                'id' => $m->id,
                'name' => $m->user->name,
                'email' => $m->user->email,
                'role' => ['id' => $m->role->id, 'key' => $m->role->key, 'name' => $m->role->name],
                'status' => $m->status,
                'mfa' => $m->user->hasMfaEnabled(),
                'locked' => $m->user->isLocked(),
                'last_login_at' => $m->user->last_login_at?->toIso8601String(),
            ])->values();

        $invitations = Invitation::with('role:id,name')->whereNull('accepted_at')->latest()->get()
            ->map(fn (Invitation $i) => ['id' => $i->id, 'email' => $i->email, 'role' => $i->role->name, 'status' => $i->status(), 'expires_at' => $i->expires_at->toIso8601String()]);

        return response()->json(['data' => ['members' => $members, 'invitations' => $invitations]]);
    }

    public function invite(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email', 'max:255'],
            'role_id' => ['required', 'integer'],
        ]);

        // El rol se busca dentro de la organización actual: un rol ajeno da «no encontrado».
        $role = Role::where('scope', 'org')->findOrFail($data['role_id']);
        $invitation = $this->invitations->invite($data['email'], $role, $request->user());

        return response()->json(['message' => "Invitación enviada a {$invitation->email}."], 201);
    }

    public function resendInvitation(Request $request, Invitation $invitation): JsonResponse
    {
        $this->invitations->resend($invitation, $request->user());

        return response()->json(['message' => 'Invitación enviada de nuevo.']);
    }

    public function revokeInvitation(Invitation $invitation): JsonResponse
    {
        $this->invitations->revoke($invitation);

        return response()->json(['message' => 'Invitación anulada.']);
    }

    public function update(Request $request, Membership $membership): JsonResponse
    {
        $data = $request->validate([
            'role_id' => ['sometimes', 'integer'],
            'status' => ['sometimes', Rule::in(['activa', 'suspendida'])],
        ]);
        $role = isset($data['role_id']) ? Role::where('scope', 'org')->findOrFail($data['role_id']) : $membership->role;
        $status = $data['status'] ?? $membership->status;

        if ($membership->user_id === $request->user()->id) {
            return response()->json(['message' => 'No puedes cambiar tu propio rol ni desactivarte.'], 422);
        }

        $losesAdmin = $membership->role->key === 'admin' && ($role->key !== 'admin' || $status !== 'activa');
        if ($losesAdmin && Membership::whereHas('role', fn ($q) => $q->where('key', 'admin'))->where('status', 'activa')->count() <= 1) {
            return response()->json(['message' => 'La organización debe tener al menos un administrador activo.'], 422);
        }

        // S14-3: reactivar a alguien ocupa un lugar del plan.
        if ($membership->status !== 'activa' && $status === 'activa') {
            app(PlanLimits::class)->assertCanAdd('users');
        }

        $before = ['rol' => $membership->role->name, 'estado' => $membership->status];
        $membership->update(['role_id' => $role->id, 'status' => $status]);
        $after = ['rol' => $role->name, 'estado' => $status];

        $this->audit->record('member.update', 'Cambió el acceso de '.$membership->user->name, $membership, $before, $after);

        return response()->json(['message' => 'Cambios guardados.']);
    }
}

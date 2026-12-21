<?php

namespace App\Support\Organizations;

use App\Models\Invitation;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\ProjectMember;
use App\Models\Role;
use App\Models\User;
use App\Support\Audit\AuditLogger;
use App\Support\Billing\PlanLimits;
use App\Support\Mail\AccessMail;
use App\Support\Mail\Templates;
use App\Support\Tenancy\OrgContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Invitaciones: el enlace vale 72 horas y una sola vez. Si el correo ya tiene cuenta (en otra
 * organización), al aceptar solo se agrega la membresía.
 */
class Invitations
{
    public const HOURS = 72;

    public function __construct(
        private readonly OrgContext $context,
        private readonly AccessMail $mailer,
        private readonly AuditLogger $audit,
    ) {}

    /** Crea la invitación en la organización actual y envía el correo. */
    public function invite(string $email, Role $role, ?User $inviter): Invitation
    {
        $email = Str::lower(trim($email));

        if ($role->scope !== 'org') {
            throw ValidationException::withMessages(['role' => 'Elige un rol de la organización.']);
        }

        $member = User::where('email', $email)->first();
        if ($member && Membership::where('user_id', $member->id)->exists()) {
            throw ValidationException::withMessages(['email' => 'Esa persona ya pertenece a la organización.']);
        }
        // S14-3: las invitaciones pendientes también ocupan un lugar del plan.
        app(PlanLimits::class)->assertCanAdd('users', 1 + Invitation::whereNull('accepted_at')->whereNull('revoked_at')->where('expires_at', '>', now())->count());

        Invitation::where('email', $email)->whereNull('accepted_at')->whereNull('revoked_at')->update(['revoked_at' => now()]);

        $token = Str::random(48);
        $invitation = Invitation::create([
            'email' => $email,
            'role_id' => $role->id,
            'token_hash' => hash('sha256', $token),
            'invited_by' => $inviter?->id,
            'expires_at' => now()->addHours(self::HOURS),
        ]);

        $this->sendMail($invitation, $token, $inviter);
        $this->audit->record('invitation.create', "Invitó a {$email} como {$role->name}", $invitation, null, ['email' => $email, 'rol' => $role->name]);

        return $invitation;
    }

    /** Vuelve a enviar con un enlace nuevo (el anterior deja de valer). */
    public function resend(Invitation $invitation, ?User $inviter): Invitation
    {
        $invitation->update(['revoked_at' => now()]);

        return $this->invite($invitation->email, $invitation->role, $inviter);
    }

    public function revoke(Invitation $invitation): void
    {
        $invitation->update(['revoked_at' => now()]);
        $this->audit->record('invitation.revoke', "Anuló la invitación de {$invitation->email}", $invitation);
    }

    /** Busca una invitación vigente por el enlace (sin organización en el contexto). */
    public function findByToken(string $token): ?Invitation
    {
        return $this->context->runAsSystem(fn () => Invitation::with(['role', 'organization', 'inviter'])
            ->where('token_hash', hash('sha256', $token))
            ->first());
    }

    /**
     * Acepta la invitación. Si la persona no tiene cuenta, la crea con el nombre y la contraseña dados.
     * Si ya la tiene, debe confirmar su contraseña actual.
     */
    public function accept(Invitation $invitation, ?string $name, string $password): User
    {
        // S14-3: si el plan bajó desde que se invitó, al aceptar se vuelve a revisar el límite de usuarios.
        app(PlanLimits::class)->assertCanAdd('users', 1, $this->context->runAsSystem(fn () => Organization::find($invitation->org_id)));

        return DB::transaction(fn () => $this->context->runForOrg($invitation->org_id, function () use ($invitation, $name, $password): User {
            $user = User::where('email', $invitation->email)->first();

            if (! $user) {
                $user = new User(['name' => $name, 'email' => $invitation->email, 'password' => $password]);
                $user->password_changed_at = now();
                $user->email_verified_at = now();
                $user->save();
            }

            Membership::forceCreate(['org_id' => $invitation->org_id, 'user_id' => $user->id, 'role_id' => $invitation->role_id, 'status' => 'activa', 'invited_by' => $invitation->invited_by]);
            if ($invitation->project_id && $invitation->project_role_id && ! ProjectMember::where('project_id', $invitation->project_id)->where('user_id', $user->id)->exists()) {
                ProjectMember::forceCreate(['org_id' => $invitation->org_id, 'project_id' => $invitation->project_id, 'user_id' => $user->id, 'role_id' => $invitation->project_role_id, 'added_by' => $invitation->invited_by]);
            }
            $invitation->forceFill(['accepted_at' => now()])->save();
            $this->audit->record('invitation.accept', "{$user->name} aceptó la invitación como {$invitation->role->name}", $invitation);

            return $user;
        }));
    }

    private function sendMail(Invitation $invitation, string $token, ?User $inviter): void
    {
        $org = Organization::find($invitation->org_id);
        $url = rtrim(config('app.frontend_url'), '/').'/invitacion/'.$token;
        $who = $inviter ? "{$inviter->name} te invitó" : 'Te invitaron';

        // Plantilla de la organización (S7b-4); el enlace lo pone siempre el sistema en el botón.
        $t = Templates::render('invitacion', ['organizacion' => $org->name, 'invita' => $inviter?->name ?? 'Alguien', 'rol' => $invitation->role->name, 'enlace' => $url], $invitation->org_id);
        $this->mailer->later('invitacion', ['to' => $invitation->email, 'subject' => $t['subject'], 'title' => 'Te invitaron a '.$org->name, 'lines' => $t['lines'] ?: ["{$who} a unirte a {$org->name}."], 'action' => 'Aceptar invitación', 'url' => $url], $invitation->expires_at);
    }
}

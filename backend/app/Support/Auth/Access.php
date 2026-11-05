<?php

namespace App\Support\Auth;

use App\Models\Membership;
use App\Models\OrgSetting;
use App\Models\User;
use App\Support\Organizations\OrgSettings;
use App\Support\Tenancy\OrgContext;

/**
 * Qué puede hacer una persona: su membresía en la organización actual, sus permisos de
 * organización y las reglas de acceso que le aplican.
 */
class Access
{
    /**
     * Membresías ya leídas en este pedido, por persona y organización: una pantalla con muchos
     * proyectos pregunta lo mismo una vez por proyecto.
     *
     * @var array<string, Membership|null>
     */
    private array $memberships = [];

    public function __construct(private readonly OrgContext $context) {}

    /** Membresía activa de la persona en la organización del contexto (o null). */
    public function membership(User $user): ?Membership
    {
        if (! $this->context->hasOrg()) {
            return null;
        }
        $key = $user->id.':'.$this->context->orgId();
        if (array_key_exists($key, $this->memberships)) {
            return $this->memberships[$key];
        }

        return $this->memberships[$key] = Membership::with('role.permissions')
            ->where('user_id', $user->id)
            ->where('status', 'activa')
            ->first();
    }

    /** @return list<string> */
    public function orgPermissions(User $user): array
    {
        return $this->membership($user)?->role?->permissions->pluck('permission')->values()->all() ?? [];
    }

    public function can(User $user, string $permission): bool
    {
        return in_array($permission, $this->orgPermissions($user), true);
    }

    public function isOrgAdmin(User $user): bool
    {
        return $this->membership($user)?->role?->key === 'admin';
    }

    /**
     * Reglas de acceso que aplican a la persona: si está en varias organizaciones, gana la más
     * estricta (más largo mínimo, menos intentos, bloqueo más largo, segundo factor más exigente).
     *
     * @return array{min_length: int, expire_days: int, max_attempts: int, lock_minutes: int, email_code: string, mfa_required: bool}
     */
    public function policyFor(User $user): array
    {
        $defaults = OrgSettings::DEFAULTS['access'];

        return $this->context->runAsSystem(function () use ($user, $defaults): array {
            $memberships = Membership::with('role')->where('user_id', $user->id)->where('status', 'activa')->get();
            $stored = OrgSetting::whereIn('org_id', $memberships->pluck('org_id'))->where('key', 'access')->get()->keyBy('org_id');

            $policy = ['min_length' => $defaults['min_length'], 'expire_days' => 0, 'max_attempts' => $defaults['max_attempts'], 'lock_minutes' => $defaults['lock_minutes'], 'email_code' => 'off', 'mfa_required' => $user->is_platform_admin || $user->mfa_required];
            $emailRank = ['off' => 0, 'on_failure' => 1, 'always' => 2];

            foreach ($memberships as $m) {
                $org = array_merge($defaults, $stored->get($m->org_id)?->value ?? []);
                $policy['min_length'] = max($policy['min_length'], (int) $org['min_length']);
                $policy['max_attempts'] = min($policy['max_attempts'], (int) $org['max_attempts']);
                $policy['lock_minutes'] = max($policy['lock_minutes'], (int) $org['lock_minutes']);
                if ((int) $org['expire_days'] > 0) {
                    $policy['expire_days'] = $policy['expire_days'] > 0 ? min($policy['expire_days'], (int) $org['expire_days']) : (int) $org['expire_days'];
                }
                if ($emailRank[$org['email_code']] > $emailRank[$policy['email_code']]) {
                    $policy['email_code'] = $org['email_code'];
                }
                if ($org['mfa'] === 'all' || ($org['mfa'] === 'admins' && $m->role?->key === 'admin')) {
                    $policy['mfa_required'] = true;
                }
            }

            if ($memberships->isEmpty()) {
                $policy['email_code'] = $defaults['email_code'];
            }

            return $policy;
        });
    }
}

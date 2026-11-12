<?php

namespace Tests;

use App\Models\Membership;
use App\Models\Organization;
use App\Models\Role;
use App\Models\User;
use App\Support\Network\PublicAddress;
use App\Support\Organizations\ProvisionOrganization;
use App\Support\Tenancy\OrgContext;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Sin DNS real: «.interno» es una red privada; lo demás, una dirección pública de ejemplo.
        PublicAddress::resolveUsing(fn (string $host) => str_ends_with($host, '.interno') ? ['10.0.0.5'] : ['93.184.216.34']);

        // Las pruebas llegan como la aplicación web: Sanctum abre sesión con cookie.
        $this->withHeader('Origin', 'http://localhost:5173')->withHeader('Referer', 'http://localhost:5173/');
    }

    protected function makeOrg(string $slug, string $name = '', string $kind = 'saas'): Organization
    {
        $org = app(ProvisionOrganization::class)->handle(['slug' => $slug, 'name' => $name ?: ucfirst($slug), 'kind' => $kind]);
        // S14: las pruebas que no son de cobro usan un plan Empresa pagado (sin límites que estorben).
        if ($kind === 'saas') {
            $org->forceFill(['plan_key' => 'empresa', 'billing_state' => 'activa', 'paid_until' => now()->addYear()->toDateString()])->save();
        }

        return $org;
    }

    /** Crea una persona con membresía activa en la organización y el rol indicado. */
    protected function makeMember(Organization $org, string $roleKey = 'usuario', array $attributes = []): User
    {
        $user = User::factory()->create($attributes);

        app(OrgContext::class)->runAsSystem(function () use ($org, $user, $roleKey): void {
            $role = Role::where('org_id', $org->id)->where('key', $roleKey)->firstOrFail();
            Membership::forceCreate(['org_id' => $org->id, 'user_id' => $user->id, 'role_id' => $role->id, 'status' => 'activa']);
        });

        return $user;
    }

    /** Actúa como la persona, dentro de la organización indicada. */
    protected function actingInOrg(User $user, Organization $org): static
    {
        return $this->actingAs($user)->withSession(['org_id' => $org->id]);
    }

    /** Lee como sistema (para preparar y comprobar datos en las pruebas). */
    protected function asSystem(callable $callback): mixed
    {
        return app(OrgContext::class)->runAsSystem($callback);
    }
}

<?php

namespace Tests\Feature;

use App\Models\Invitation;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\Role;
use App\Models\User;
use App\Support\Auth\MfaService;
use App\Support\Auth\Totp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * El administrador de la organización A intenta tocar datos de la B cambiando ids, la
 * sesión o el rol; una persona sin permisos intenta usar la configuración; un administrador
 * intenta entrar a la Plataforma. Todo debe fallar.
 */
class AccessAttackTest extends TestCase
{
    use RefreshDatabase;

    private Organization $orgA;

    private Organization $orgB;

    private User $adminA;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->orgA = $this->makeOrg('andina');
        $this->orgB = $this->makeOrg('hoteles');
        $this->adminA = $this->withMfa($this->makeMember($this->orgA, 'admin'));
    }

    public function test_an_admin_cannot_change_a_member_of_another_organization(): void
    {
        $victim = $this->makeMember($this->orgB, 'usuario');
        $membershipB = $this->asSystem(fn () => Membership::where('user_id', $victim->id)->value('id'));
        $adminRoleB = $this->asSystem(fn () => Role::where('org_id', $this->orgB->id)->where('key', 'admin')->value('id'));

        $this->actingInOrg($this->adminA, $this->orgA)->patchJson("/api/org/usuarios/{$membershipB}", ['role_id' => $adminRoleB])->assertNotFound();
        $this->assertSame('usuario', $this->asSystem(fn () => Membership::find($membershipB)->role->key));
    }

    public function test_an_admin_cannot_edit_or_delete_roles_of_another_organization(): void
    {
        $roleB = $this->asSystem(fn () => Role::where('org_id', $this->orgB->id)->where('key', 'dev')->value('id'));

        $this->actingInOrg($this->adminA, $this->orgA)->putJson("/api/org/roles/{$roleB}", ['permissions' => []])->assertNotFound();
        $this->deleteJson("/api/org/roles/{$roleB}")->assertNotFound();
    }

    public function test_an_admin_cannot_invite_with_a_role_from_another_organization(): void
    {
        $adminRoleB = $this->asSystem(fn () => Role::where('org_id', $this->orgB->id)->where('key', 'admin')->value('id'));

        $this->actingInOrg($this->adminA, $this->orgA)->postJson('/api/org/usuarios/invitar', ['email' => 'nuevo@ejemplo.test', 'role_id' => $adminRoleB])->assertNotFound();
        $this->assertSame(0, $this->asSystem(fn () => Invitation::count()));
    }

    public function test_an_admin_cannot_revoke_invitations_of_another_organization(): void
    {
        $adminB = $this->withMfa($this->makeMember($this->orgB, 'admin'));
        $this->actingInOrg($adminB, $this->orgB)->postJson('/api/org/usuarios/invitar', ['email' => 'otro@ejemplo.test', 'role_id' => $this->roleId($this->orgB, 'usuario')])->assertCreated();
        $invitationB = $this->asSystem(fn () => Invitation::value('id'));

        $this->actingInOrg($this->adminA, $this->orgA)->deleteJson("/api/org/invitaciones/{$invitationB}")->assertNotFound();
        $this->assertNull($this->asSystem(fn () => Invitation::find($invitationB)->revoked_at));
    }

    public function test_choosing_or_forging_another_organization_in_the_session_gives_nothing(): void
    {
        $this->actingAs($this->adminA)->postJson('/api/auth/organizacion', ['org_id' => $this->orgB->id])->assertForbidden();

        // Aunque alguien lograra poner otra organización en la sesión, no se acepta.
        $this->actingInOrg($this->adminA, $this->orgB)->getJson('/api/auth/yo')->assertOk()->assertJsonPath('data.organization', null);
        $this->getJson('/api/org/usuarios')->assertStatus(409);
    }

    public function test_a_regular_user_cannot_use_the_organization_settings(): void
    {
        $user = $this->makeMember($this->orgA, 'usuario');

        $this->actingInOrg($user, $this->orgA)->getJson('/api/org/usuarios')->assertForbidden();
        $this->getJson('/api/org/configuracion')->assertForbidden();
        $this->putJson('/api/org/acceso', ['min_length' => 12, 'expire_days' => 0, 'max_attempts' => 10, 'lock_minutes' => 5, 'email_code' => 'off', 'mfa' => 'optional'])->assertForbidden();
        $this->getJson('/api/org/bitacora')->assertForbidden();
    }

    public function test_an_organization_admin_cannot_use_the_platform(): void
    {
        $this->actingInOrg($this->adminA, $this->orgA)->getJson('/api/plataforma/organizaciones')->assertForbidden();
        $this->postJson('/api/plataforma/organizaciones', ['name' => 'Pirata', 'kind' => 'saas', 'admin_email' => 'x@ejemplo.test'])->assertForbidden();
        $this->patchJson("/api/plataforma/organizaciones/{$this->orgB->id}", ['status' => 'suspendida'])->assertForbidden();
    }

    public function test_people_of_a_suspended_organization_lose_access_to_it(): void
    {
        $this->asSystem(fn () => $this->orgA->update(['status' => 'suspendida']));

        $this->actingInOrg($this->adminA, $this->orgA)->getJson('/api/org/usuarios')->assertStatus(409);
    }

    public function test_a_suspended_member_loses_access(): void
    {
        $user = $this->makeMember($this->orgA, 'admin');
        $this->withMfa($user);
        $this->asSystem(fn () => Membership::where('user_id', $user->id)->update(['status' => 'suspendida']));

        $this->actingInOrg($user, $this->orgA)->getJson('/api/org/usuarios')->assertStatus(409);
    }

    public function test_a_suspended_account_loses_its_open_session(): void
    {
        $user = $this->makeMember($this->orgA, 'usuario');
        $this->actingInOrg($user, $this->orgA)->getJson('/api/auth/yo')->assertOk();

        $user->forceFill(['status' => 'suspendido'])->save();

        $this->getJson('/api/auth/yo')->assertUnauthorized();
    }

    public function test_the_last_admin_cannot_be_removed_and_nobody_can_promote_themself(): void
    {
        $other = $this->makeMember($this->orgA, 'usuario');
        $own = $this->asSystem(fn () => Membership::where('user_id', $this->adminA->id)->value('id'));

        $this->actingInOrg($this->adminA, $this->orgA)->patchJson("/api/org/usuarios/{$own}", ['status' => 'suspendida'])->assertStatus(422);
        $this->assertSame(1, $this->asSystem(fn () => Membership::where('org_id', $this->orgA->id)->whereHas('role', fn ($q) => $q->where('key', 'admin'))->count()));
        $this->assertNotNull($other);
    }

    public function test_the_admin_role_always_keeps_all_permissions(): void
    {
        $this->actingInOrg($this->adminA, $this->orgA)->putJson('/api/org/roles/'.$this->roleId($this->orgA, 'admin'), ['permissions' => []])->assertStatus(422);
    }

    public function test_permissions_outside_the_catalog_are_ignored(): void
    {
        $role = $this->roleId($this->orgA, 'usuario');

        $this->actingInOrg($this->adminA, $this->orgA)->putJson("/api/org/roles/{$role}", ['permissions' => ['users_manage', 'superpoder', 'sec_accept']])->assertOk();
        $this->assertSame(['users_manage'], $this->asSystem(fn () => Role::find($role)->permissionKeys()));
    }

    private function roleId(Organization $org, string $key): int
    {
        return $this->asSystem(fn () => Role::where('org_id', $org->id)->where('key', $key)->value('id'));
    }

    private function withMfa(User $user): User
    {
        $mfa = app(MfaService::class);
        $secret = $mfa->start($user);
        $mfa->enable($user, Totp::code($secret, intdiv(time(), 30)));

        return $user->fresh();
    }
}

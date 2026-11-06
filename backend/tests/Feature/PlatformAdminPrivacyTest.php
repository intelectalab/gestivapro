<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Organization;
use App\Models\User;
use App\Support\Auth\MfaService;
use App\Support\Auth\Totp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * Los datos de un superadministrador no se ven: ni la organización donde también es Administrador
 * (listas, personas, búsqueda, bitácora) ni otro superadministrador (Plataforma › Usuarios y bitácora
 * global). Solo él ve su propio nombre.
 */
class PlatformAdminPrivacyTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    private User $admin;

    private User $superA;

    private User $superB;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Cache::flush();
        // Como en PlatformWatchTest: la plataforma lee con la conexión normal dentro de la transacción de la prueba.
        config(['database.connections.platform.username' => '']);
        $this->org = $this->makeOrg('gsc', 'GSC', 'interna');
        $this->admin = $this->withMfa($this->makeMember($this->org, 'admin', ['name' => 'Ana Admin', 'email' => 'ana@gsc.test']));
        $this->superA = $this->superadmin('Sofía Súper', 'sofia@plataforma.test');
        $this->superB = $this->superadmin('Bruno Súper', 'bruno@plataforma.test');
        $this->asSystem(fn () => AuditLog::forceCreate(['org_id' => $this->org->id, 'user_id' => $this->superA->id, 'action' => 'settings.update', 'summary' => 'Cambió el logo']));
    }

    public function test_the_organization_does_not_see_superadmins_in_people_lists_profiles_search_or_log(): void
    {
        $this->actingInOrg($this->admin, $this->org);

        $emails = collect($this->getJson('/api/org/usuarios')->assertOk()->json('data.members'))->pluck('email');
        $this->assertContains('ana@gsc.test', $emails);
        $this->assertNotContains('sofia@plataforma.test', $emails);

        $people = collect($this->getJson('/api/equipos')->assertOk()->json('data.people'))->pluck('name');
        $this->assertContains('Ana Admin', $people);
        $this->assertNotContains('Sofía Súper', $people);

        $this->getJson("/api/personas/{$this->superA->id}")->assertNotFound();
        $found = collect($this->getJson('/api/buscar?q=Sofía')->assertOk()->json('data.results'))->where('type', 'persona');
        $this->assertCount(0, $found);

        $log = $this->getJson('/api/org/bitacora')->assertOk();
        $this->assertSame(User::HIDDEN_NAME, collect($log->json('data'))->firstWhere('summary', 'Cambió el logo')['user']);
        $this->assertStringNotContainsString('Sofía', $log->getContent());
    }

    public function test_another_superadmin_does_not_see_them_and_each_one_sees_only_their_own_name(): void
    {
        $this->actingAs($this->superB);

        $emails = collect($this->getJson('/api/plataforma/usuarios')->assertOk()->json('data'))->pluck('email');
        $this->assertContains('ana@gsc.test', $emails);
        $this->assertNotContains('sofia@plataforma.test', $emails);
        $this->assertNotContains('bruno@plataforma.test', $emails); // tampoco a sí mismo

        $this->assertSame(0, $this->getJson('/api/plataforma/bitacora?user=sofia@plataforma.test')->assertOk()->json('data.total'));
        $rows = collect($this->getJson('/api/plataforma/bitacora')->assertOk()->json('data.rows'));
        $this->assertSame(User::HIDDEN_NAME, $rows->firstWhere('summary', 'Cambió el logo')['user']);

        // Quien hizo la acción sí se ve a sí mismo.
        $this->actingAs($this->superA);
        $rows = collect($this->getJson('/api/plataforma/bitacora')->assertOk()->json('data.rows'));
        $this->assertSame('Sofía Súper', $rows->firstWhere('summary', 'Cambió el logo')['user']);
        $this->assertSame('Sofía Súper', $this->getJson('/api/auth/yo')->assertOk()->json('data.user.name'));
    }

    public function test_what_is_saved_as_a_copy_never_keeps_the_real_name(): void
    {
        $this->assertSame(User::HIDDEN_NAME, $this->superA->publicName());
        $this->assertSame('Ana Admin', $this->admin->publicName());
    }

    private function superadmin(string $name, string $email): User
    {
        return $this->withMfa($this->makeMember($this->org, 'admin', ['name' => $name, 'email' => $email, 'is_platform_admin' => true]));
    }

    private function withMfa(User $user): User
    {
        $mfa = app(MfaService::class);
        $mfa->enable($user, Totp::code($mfa->start($user), intdiv(time(), 30)));

        return $user->fresh();
    }
}

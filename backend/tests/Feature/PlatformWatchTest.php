<?php

namespace Tests\Feature;

use App\Mail\NoticeMail;
use App\Models\AuditLog;
use App\Models\Organization;
use App\Models\User;
use App\Support\Auth\MfaService;
use App\Support\Auth\Totp;
use App\Support\Ops\Incidents;
use App\Support\Ops\PlatformDb;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * S9 · Plataforma: actividad por organización (solo números), incidentes, IP bloqueadas a mano y
 * bitácora global con registro de cada consulta; el usuario de base de plataforma es de solo lectura.
 * Ataques: un administrador de organización no entra; no se puede bloquear la propia IP ni rangos enormes.
 */
class PlatformWatchTest extends TestCase
{
    use RefreshDatabase;

    private User $super;

    private string $platformUser = '';

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Cache::flush();
        // Las pruebas corren dentro de una transacción que otra conexión no ve: aquí la plataforma lee con
        // la conexión normal (en modo sistema). La conexión de solo lectura real se prueba aparte.
        $this->platformUser = (string) config('database.connections.platform.username');
        config(['database.connections.platform.username' => '']);
        $gsc = $this->makeOrg('gsc', 'GSC', 'interna');
        $andina = $this->makeOrg('andina', 'Comercial Andina');
        $this->actingInOrg($this->makeMember($andina, 'admin'), $andina);
        $this->asSystem(fn () => AuditLog::forceCreate(['org_id' => $andina->id, 'action' => 'users.invite', 'summary' => 'Invitó a 2 usuarios']));
        $this->super = User::factory()->create(['is_platform_admin' => true]);
        $mfa = app(MfaService::class);
        $mfa->enable($this->super, Totp::code($mfa->start($this->super), intdiv(time(), 30)));
        $this->actingAs($this->super->fresh());
    }

    public function test_activity_and_global_audit_are_for_superadmin_and_views_are_logged(): void
    {
        $rows = collect($this->getJson('/api/plataforma/actividad')->assertOk()->json('data.rows'));
        $this->assertEqualsCanonicalizing(['GSC', 'Comercial Andina'], $rows->pluck('name')->all());
        $this->assertArrayNotHasKey('issues', $rows->first()); // solo números

        $andina = Organization::where('slug', 'andina')->value('id');
        $audit = $this->getJson("/api/plataforma/bitacora?org_id={$andina}")->assertOk();
        $this->assertSame('Invitó a 2 usuarios', $audit->json('data.rows.0.summary'));
        $this->assertTrue($this->asSystem(fn () => AuditLog::where('action', 'platform.audit_view')->where('user_id', $this->super->id)->exists()));
        $this->get('/api/plataforma/bitacora?csv=1')->assertOk()->assertHeader('Content-Type', 'text/csv; charset=UTF-8');

        $admin = $this->makeMember(Organization::where('slug', 'gsc')->first(), 'lider_proyectos');
        $this->actingInOrg($admin, Organization::where('slug', 'gsc')->first())->getJson('/api/plataforma/bitacora')->assertForbidden();
        $this->getJson('/api/plataforma/incidentes')->assertForbidden();
    }

    public function test_platform_connection_cannot_write(): void
    {
        config(['database.connections.platform.username' => $this->platformUser]);
        if (! PlatformDb::configured()) {
            $this->markTestSkipped('Sin usuario de base de plataforma en este entorno.');
        }
        DB::purge('platform');
        $this->assertGreaterThanOrEqual(0, DB::connection('platform')->table('organizations')->count()); // puede leer
        $this->expectException(QueryException::class);
        DB::connection('platform')->table('organizations')->update(['name' => 'cambiado']);
    }

    public function test_ip_blocks_cut_requests_but_not_your_own_ip(): void
    {
        $this->postJson('/api/plataforma/ip-bloqueadas', ['cidr' => '127.0.0.1', 'duration' => '24h', 'reason' => 'Prueba de bloqueo'])->assertStatus(422); // es la propia IP
        $this->postJson('/api/plataforma/ip-bloqueadas', ['cidr' => '10.0.0.0/8', 'duration' => '24h', 'reason' => 'Rango gigante'])->assertStatus(422);
        $this->postJson('/api/plataforma/ip-bloqueadas', ['cidr' => 'no-es-ip', 'duration' => '24h', 'reason' => 'Mala'])->assertStatus(422);
        $this->postJson('/api/plataforma/ip-bloqueadas', ['cidr' => '203.0.113.0/24', 'duration' => '7d', 'reason' => 'Ataque de fuerza bruta'])->assertCreated();

        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])->getJson('/api/plataforma/actividad')->assertForbidden()->assertJsonPath('message', 'El acceso desde tu red está bloqueado. Si crees que es un error, escribe al soporte.');
        $this->assertNotSame(403, $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])->getJson('/api/salud')->status()); // la salud sigue respondiendo
        $id = DB::table('ip_blocks')->value('id');
        $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1'])->deleteJson("/api/plataforma/ip-bloqueadas/{$id}")->assertOk();
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])->getJson('/api/plataforma/actividad')->assertOk();
        $this->assertTrue($this->asSystem(fn () => AuditLog::where('action', 'platform.ip_block')->exists()));
    }

    public function test_incidents_are_recorded_deduplicated_and_runner_down_detected(): void
    {
        Incidents::record('correo_fallido', 'alerta', 'SMTP sin respuesta', null, null, 'x');
        Incidents::record('correo_fallido', 'alerta', 'SMTP sin respuesta', null, null, 'x');
        $this->assertSame(1, DB::table('platform_incidents')->count());
        $this->assertSame(2, (int) DB::table('platform_incidents')->value('count'));

        DB::table('scan_runners')->insert(['name' => 'runner-02', 'kind' => 'codigo', 'prefix' => 'tfr_abcd', 'token_hash' => str_repeat('b', 64), 'status' => 'activo', 'last_seen_at' => now()->subMinutes(30), 'created_at' => now(), 'updated_at' => now()]);
        $this->artisan('tfa:platform-watch')->assertSuccessful();
        $this->artisan('tfa:platform-watch')->assertSuccessful();
        $this->assertSame(1, DB::table('platform_incidents')->where('kind', 'runner_caido')->count());
        Mail::assertSent(NoticeMail::class, 1); // un solo correo por runner y día
        $this->assertSame('runner_caido', collect($this->getJson('/api/plataforma/incidentes?severity=grave')->json('data.rows'))->first()['kind']);
    }
}

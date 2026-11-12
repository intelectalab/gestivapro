<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Organization;
use App\Models\ScanJob;
use App\Models\User;
use App\Models\ZapAuthProfile;
use App\Support\Auth\MfaService;
use App\Support\Auth\Totp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * S35 · ZAP con sesión iniciada (SEC-21): hasta 3 usuarios con roles distintos, cifrados y nunca en la bitácora ni en la
 * pantalla; el runner DAST prueba el inicio de sesión antes de usarlo; en producción solo pasivo salvo autorización del
 * líder; el runner recibe la sesión solo al tomar el trabajo y el informe dice si se perdió.
 */
class ZapSessionTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    private User $leader;

    private int $site;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Storage::fake('local');
        $this->org = $this->makeOrg('gsc', 'GSC', 'interna');
        $this->leader = $this->makeMember($this->org, 'lider_proyectos');
        $this->actingInOrg($this->leader, $this->org)->postJson('/api/proyectos', ['name' => 'Portal', 'key' => 'PCL', 'template' => 'scrum', 'lifecycle' => 'agil', 'visibility' => 'privado'])->assertCreated();
        $this->site = (int) $this->postJson('/api/proyectos/PCL/seguridad/activos', ['kind' => 'url', 'ref' => 'https://qa.pagos-pcl.pe', 'criticality' => 'alta'])->json('data.id');
        $this->post("/api/proyectos/PCL/seguridad/activos/{$this->site}/carta", ['file' => UploadedFile::fake()->createWithContent('carta.pdf', "%PDF-1.7\n"), 'expires_on' => now()->addMonth()->toDateString()], ['Accept' => 'application/json'])->assertOk();
        $this->verifyDomain('PCL', $this->site);
    }

    private function profile(array $extra = []): array
    {
        return $extra + [
            'method' => 'form', 'login_url' => 'https://qa.pagos-pcl.pe/ingresar', 'login_body' => 'email={%username%}&password={%password%}',
            'logged_in_regex' => 'Cerrar sesión', 'check_path' => '/mi-cuenta', 'exclude_paths' => ['/admin/*'], 'environment' => 'pruebas',
            'users' => [['role' => 'cliente', 'username' => 'cliente@prueba.pe', 'password' => 'Clave-de-prueba-1'], ['role' => 'admin', 'username' => 'admin@prueba.pe', 'password' => 'Clave-de-prueba-2']],
        ];
    }

    public function test_profile_login_test_session_payload_and_lost_session(): void
    {
        $this->putJson("/api/proyectos/PCL/seguridad/activos/{$this->site}/sesion", $this->profile(['users' => [['role' => 'a', 'username' => 'x', 'password' => 'y'], ['role' => 'b', 'username' => 'x', 'password' => 'y'], ['role' => 'c', 'username' => 'x', 'password' => 'y'], ['role' => 'd', 'username' => 'x', 'password' => 'y']]]))->assertStatus(422);
        $this->putJson("/api/proyectos/PCL/seguridad/activos/{$this->site}/sesion", $this->profile(['login_body' => 'email=x']))->assertStatus(422);
        $this->putJson("/api/proyectos/PCL/seguridad/activos/{$this->site}/sesion", $this->profile(['users' => [['role' => 'a', 'username' => 'x', 'password' => 'y'], ['role' => 'a', 'username' => 'z', 'password' => 'w']]]))->assertStatus(422);
        $this->putJson("/api/proyectos/PCL/seguridad/activos/{$this->site}/sesion", $this->profile(['login_url' => 'https://atacante.example/ingresar']))->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'mismo sitio'));
        $saved = $this->putJson("/api/proyectos/PCL/seguridad/activos/{$this->site}/sesion", $this->profile())->assertOk();
        $this->assertSame('en_prueba', $saved->json('data.test_status'));
        $this->assertStringNotContainsString('Clave-de-prueba', $saved->getContent());
        $this->assertStringNotContainsString('Clave-de-prueba', (string) $this->asSystem(fn () => AuditLog::pluck('after')->toJson()));
        $this->assertStringNotContainsString('Clave-de-prueba', (string) $this->asSystem(fn () => ZapAuthProfile::first()->getRawOriginal('users_encrypted')));

        // Se guarda de nuevo sin escribir las contraseñas: se conservan.
        $again = $this->profile();
        $again['users'][0]['password'] = '';
        $this->putJson("/api/proyectos/PCL/seguridad/activos/{$this->site}/sesion", $again)->assertOk();
        $this->assertSame('Clave-de-prueba-1', $this->asSystem(fn () => ZapAuthProfile::first()->users()[0]['password']));
        // Si cambia la dirección del inicio de sesión, las contraseñas guardadas no se reutilizan.
        $this->putJson("/api/proyectos/PCL/seguridad/activos/{$this->site}/sesion", ['login_url' => 'https://login.qa.pagos-pcl.pe/ingresar'] + $again)->assertStatus(422);

        // El runner de código no prueba sesiones; el DAST sí, y recibe las credenciales solo ahí.
        $this->runner($this->makeRunner('codigo'))->postJson('/api/runner/prueba-sesion')->assertNoContent();
        $dast = $this->makeRunner('dast');
        $test = $this->runner($dast)->postJson('/api/runner/prueba-sesion')->assertOk()->json('data');
        $this->assertSame('Clave-de-prueba-2', $test['users'][1]['password']);
        $this->runner($dast)->postJson("/api/runner/prueba-sesion/{$test['id']}", ['results' => [['role' => 'cliente', 'ok' => true], ['role' => 'admin', 'ok' => false, 'detail' => 'no aparece el texto de sesión activa']]])->assertOk();
        $this->assertSame('falla', $this->asSystem(fn () => ZapAuthProfile::first())->test_status);

        // Mientras la prueba no pase, ZAP escanea sin sesión.
        $this->actingInOrg($this->leader, $this->org)->postJson('/api/proyectos/PCL/seguridad/escaneos', ['asset_id' => $this->site])->assertCreated();
        $job = $this->runner($dast)->postJson('/api/runner/trabajo')->assertOk()->json('data');
        $this->assertNull($job['source']['zap_auth']);
        $this->runner($dast)->post("/api/runner/trabajos/{$job['id']}/resultados", ['status' => 'fallo', 'error' => 'prueba'])->assertOk();

        $this->actingInOrg($this->leader, $this->org)->postJson("/api/proyectos/PCL/seguridad/activos/{$this->site}/sesion/probar")->assertOk();
        $test = $this->runner($dast)->postJson('/api/runner/prueba-sesion')->assertOk()->json('data');
        $this->runner($dast)->postJson("/api/runner/prueba-sesion/{$test['id']}", ['results' => [['role' => 'cliente', 'ok' => true], ['role' => 'admin', 'ok' => true]]])->assertOk();

        $this->actingInOrg($this->leader, $this->org)->postJson('/api/proyectos/PCL/seguridad/escaneos', ['asset_id' => $this->site])->assertCreated();
        $job = $this->runner($dast)->postJson('/api/runner/trabajo')->assertOk()->json('data');
        $this->assertSame('form', $job['source']['zap_auth']['method']);
        $this->assertCount(2, $job['source']['zap_auth']['users']);
        $this->assertStringNotContainsString('Clave-de-prueba', $this->asSystem(fn () => ScanJob::find($job['id']))->log);

        // El informe dice que la sesión se perdió.
        $zap = json_encode(['@programName' => 'ZAP', '@version' => '2.17.0', 'site' => [['@name' => 'https://qa.pagos-pcl.pe', 'alerts' => []]]]);
        $this->runner($dast)->post("/api/runner/trabajos/{$job['id']}/resultados", ['status' => 'ok', 'files' => [UploadedFile::fake()->createWithContent('zap.json', $zap), UploadedFile::fake()->createWithContent('zap-sesion.json', json_encode(['gestivapro_zap_session' => ['lost' => true, 'detail' => 'no aparece el texto de sesión activa']]))]])->assertSuccessful();
        $done = $this->asSystem(fn () => ScanJob::find($job['id']));
        $this->assertSame('perdida', $done->summary['sesion']);
        $this->assertTrue($done->with_session);
        $this->assertStringContainsString('se perdió', $done->log);
    }

    public function test_in_production_only_passive_unless_the_leader_authorizes(): void
    {
        $this->putJson("/api/proyectos/PCL/seguridad/activos/{$this->site}/sesion", $this->profile(['environment' => 'produccion']))->assertOk();
        $this->asSystem(fn () => ZapAuthProfile::first()->forceFill(['test_status' => 'ok'])->save());
        $this->putJson("/api/proyectos/PCL/seguridad/activos/{$this->site}/perfil", ['engines' => ['zap'], 'schedule' => 'manual', 'run_hour' => 2, 'run_weekday' => 1, 'timeout_min' => 30, 'zap_mode' => 'activo'])->assertSuccessful();
        $this->putJson("/api/proyectos/PCL/seguridad/activos/{$this->site}/politica", ['windows' => [], 'max_rps' => 5, 'max_minutes' => 30, 'contact_name' => 'Ana (cliente)'])->assertOk();

        $this->postJson('/api/proyectos/PCL/seguridad/escaneos', ['asset_id' => $this->site])->assertStatus(422)->assertJsonPath('errors.asset_id.0', fn ($m) => str_contains($m, 'solo se escanea en pasivo'));
        $this->postJson("/api/proyectos/PCL/seguridad/activos/{$this->site}/sesion/autorizar-activo", ['reason' => 'corto'])->assertStatus(422);
        $this->postJson("/api/proyectos/PCL/seguridad/activos/{$this->site}/sesion/autorizar-activo", ['reason' => 'Ventana acordada con el cliente para el pentest'])->assertOk();
        $this->assertTrue($this->asSystem(fn () => AuditLog::where('action', 'security.zap_active_authorized')->exists()));
        $this->postJson('/api/proyectos/PCL/seguridad/escaneos', ['asset_id' => $this->site])->assertCreated();

        // Otra organización no ve el perfil.
        $other = $this->makeOrg('otra', 'Otra');
        $this->actingInOrg($this->makeMember($other, 'lider_proyectos'), $other)->getJson("/api/proyectos/PCL/seguridad/activos/{$this->site}/sesion")->assertNotFound();
    }

    private function makeRunner(string $kind): string
    {
        $mfa = app(MfaService::class);
        $super = User::factory()->create(['is_platform_admin' => true]);
        $mfa->enable($super, Totp::code($mfa->start($super), intdiv(time(), 30)));

        return $this->actingAs($super->fresh())->postJson('/api/plataforma/runners', ['name' => $kind.'-'.Str::random(4), 'kind' => $kind])->assertCreated()->json('data.token');
    }

    private function runner(string $token): static
    {
        $this->flushSession();
        app('auth')->forgetGuards();

        return $this->withHeaders(['Authorization' => "Bearer {$token}", 'Accept' => 'application/json', 'Origin' => '', 'Referer' => '']);
    }

    public function actingAs($user, $guard = null)
    {
        unset($this->defaultHeaders['Authorization']);
        $this->withHeader('Origin', 'http://localhost:5173')->withHeader('Referer', 'http://localhost:5173/');

        return parent::actingAs($user, $guard);
    }
}

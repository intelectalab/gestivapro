<?php

namespace Tests\Feature;

use App\Models\AuditStandard;
use App\Models\Finding;
use App\Models\Organization;
use App\Models\Project;
use App\Models\Role;
use App\Models\SecAsset;
use App\Models\User;
use App\Support\Auth\MfaService;
use App\Support\Auth\Totp;
use App\Support\Security\ResultParser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * S13 · Modelo de amenazas con su puerta, sugerencias de controles, cobertura ampliada (API con
 * OpenAPI, app móvil con MobSF, nube con Prowler, datos personales enmascarados) y el runner.
 * Ataques: roles sin permiso, otra organización, credenciales que nunca vuelven y datos sin enmascarar.
 */
class CoverageAndThreatsTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    private User $leader;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Storage::fake('local');
        $this->org = $this->makeOrg('gsc', 'GSC', 'interna');
        $this->leader = $this->makeMember($this->org, 'lider_proyectos');
        $this->actingInOrg($this->leader, $this->org)->postJson('/api/proyectos', ['name' => 'Portal', 'key' => 'PCL', 'template' => 'scrum', 'lifecycle' => 'agil', 'visibility' => 'privado'])->assertCreated();
    }

    public function test_threat_model_approval_drives_the_lifecycle_gate(): void
    {
        $this->getJson('/api/proyectos/PCL/seguridad/modelo-amenazas')->assertOk()->assertJsonPath('data.model', null)->assertJsonPath('data.required', false);
        $this->assertSame('cumple', $this->gateState()); // la organización no lo exige

        $this->postJson('/api/proyectos/PCL/seguridad/modelo-amenazas/amenazas', ['category' => 'S', 'threat' => 'Suplantar a un cliente con su sesión robada', 'residual' => 'media'])->assertCreated();
        $this->postJson('/api/proyectos/PCL/seguridad/modelo-amenazas/aprobar')->assertStatus(422); // falta el control
        $id = $this->getJson('/api/proyectos/PCL/seguridad/modelo-amenazas')->json('data.model.threats.0.id');
        $this->putJson("/api/proyectos/PCL/seguridad/modelo-amenazas/amenazas/{$id}", ['category' => 'S', 'threat' => 'Suplantar a un cliente con su sesión robada', 'control' => 'Sesión de 2 h, cookie segura y segundo factor', 'residual' => 'baja'])->assertOk();

        // La organización lo exige: sin aprobar, la puerta falla.
        $admin = $this->withMfa($this->makeMember($this->org, 'admin'));
        $delivery = $this->actingInOrg($admin, $this->org)->getJson('/api/org/configuracion')->json('data.delivery');
        $this->putJson('/api/org/seguridad-entrega', array_merge(array_diff_key($delivery, ['require_threat_model' => 1]), ['require_threat_model' => true]))->assertOk();
        $this->actingInOrg($this->leader, $this->org);
        $this->assertSame('falla', $this->gateState());

        $dev = $this->addToProject('dev');
        $this->actingInOrg($dev, $this->org)->postJson('/api/proyectos/PCL/seguridad/modelo-amenazas/aprobar')->assertForbidden();
        $this->postJson('/api/proyectos/PCL/seguridad/modelo-amenazas/amenazas', ['category' => 'T', 'threat' => 'x', 'residual' => 'baja'])->assertForbidden();

        $this->actingInOrg($this->leader, $this->org)->postJson('/api/proyectos/PCL/seguridad/modelo-amenazas/aprobar')->assertOk();
        $this->assertSame('cumple', $this->gateState());

        // Un cambio después de aprobar lo devuelve a «por aprobar».
        $this->postJson('/api/proyectos/PCL/seguridad/modelo-amenazas/amenazas', ['category' => 'I', 'threat' => 'Fuga de datos de pago en registros', 'control' => 'Enmascarar antes de escribir', 'residual' => 'baja'])->assertCreated();
        $this->getJson('/api/proyectos/PCL/seguridad/modelo-amenazas')->assertJsonPath('data.model.status', 'borrador');
        $this->assertSame('falla', $this->gateState());

        $other = $this->makeOrg('otra', 'Otra');
        $outsider = $this->withMfa($this->makeMember($other, 'admin'));
        $this->actingInOrg($outsider, $other)->getJson('/api/proyectos/PCL/seguridad/modelo-amenazas')->assertNotFound();
    }

    public function test_api_mobile_and_cloud_assets_files_credentials_and_runner_payload(): void
    {
        $api = $this->postJson('/api/proyectos/PCL/seguridad/activos', ['kind' => 'api', 'ref' => 'http://qa.pagos.example.com/api', 'criticality' => 'alta'])->assertStatus(422); // solo https
        $api = (int) $this->postJson('/api/proyectos/PCL/seguridad/activos', ['kind' => 'api', 'ref' => 'https://qa.pagos.example.com/api', 'criticality' => 'alta'])->assertCreated()->json('data.id');
        $this->post("/api/proyectos/PCL/seguridad/activos/{$api}/archivo", ['file' => UploadedFile::fake()->createWithContent('notas.yaml', "titulo: no soy openapi\n")], ['Accept' => 'application/json'])->assertStatus(422);
        $this->post("/api/proyectos/PCL/seguridad/activos/{$api}/archivo", ['file' => UploadedFile::fake()->createWithContent('openapi.yaml', "openapi: 3.0.0\ninfo: {title: Pagos, version: '1'}\npaths: {/pagos/{id}: {get: {responses: {'200': {description: ok}}}}}\n")], ['Accept' => 'application/json'])->assertOk();
        $this->postJson('/api/proyectos/PCL/seguridad/escaneos', ['asset_id' => $api])->assertStatus(422); // falta la carta
        $this->post("/api/proyectos/PCL/seguridad/activos/{$api}/carta", ['file' => UploadedFile::fake()->createWithContent('carta.pdf', "%PDF-1.4\nCarta\n%%EOF"), 'expires_on' => now()->addMonth()->toDateString()], ['Accept' => 'application/json'])->assertOk();
        $this->putJson("/api/proyectos/PCL/seguridad/activos/{$api}/credenciales", ['auth_header' => 'Bearer prueba.usuario.token'])->assertOk();
        $this->verifyDomain('PCL', $api);
        // S31: las pruebas activas de API necesitan su política.
        $this->putJson("/api/proyectos/PCL/seguridad/activos/{$api}/politica", ['windows' => [], 'max_rps' => 5, 'max_minutes' => 30, 'contact_name' => 'Ana (cliente)'])->assertOk();
        $this->postJson('/api/proyectos/PCL/seguridad/escaneos', ['asset_id' => $api])->assertSuccessful();

        $apk = new \ZipArchive;
        $tmp = tempnam(sys_get_temp_dir(), 'apk');
        $apk->open($tmp, \ZipArchive::OVERWRITE);
        $apk->addFromString('AndroidManifest.xml', '<manifest/>');
        $apk->close();
        $movil = (int) $this->postJson('/api/proyectos/PCL/seguridad/activos', ['kind' => 'movil', 'ref' => 'reservas-1.0.apk', 'criticality' => 'media'])->assertCreated()->json('data.id');
        $this->post("/api/proyectos/PCL/seguridad/activos/{$movil}/archivo", ['file' => UploadedFile::fake()->createWithContent('reservas-1.0.apk', (string) file_get_contents($tmp))], ['Accept' => 'application/json'])->assertOk();

        $nube = (int) $this->postJson('/api/proyectos/PCL/seguridad/activos', ['kind' => 'nube', 'ref' => 'aws:123456789012', 'criticality' => 'alta'])->assertCreated()->json('data.id');
        $this->postJson('/api/proyectos/PCL/seguridad/escaneos', ['asset_id' => $nube])->assertStatus(422); // sin credenciales
        $this->putJson("/api/proyectos/PCL/seguridad/activos/{$nube}/credenciales", ['access_key_id' => 'clave', 'secret_access_key' => 'x'])->assertStatus(422);
        $this->putJson("/api/proyectos/PCL/seguridad/activos/{$nube}/credenciales", ['access_key_id' => 'AKIAEJEMPLO1234567', 'secret_access_key' => 'secretoDePruebaQueNoEsReal1234'])->assertOk();
        $assets = $this->getJson('/api/proyectos/PCL/seguridad/activos')->assertOk();
        $this->assertStringNotContainsString('secretoDePrueba', $assets->getContent());
        $this->assertStringNotContainsString('prueba.usuario.token', $assets->getContent());
        $this->postJson('/api/proyectos/PCL/seguridad/escaneos', ['asset_id' => $nube])->assertSuccessful();

        // Un desarrollador no guarda credenciales.
        $dev = $this->addToProject('dev');
        $this->actingInOrg($dev, $this->org)->putJson("/api/proyectos/PCL/seguridad/activos/{$nube}/credenciales", ['access_key_id' => 'AKIAEJEMPLO1234567', 'secret_access_key' => 'otraClaveDePrueba12345678'])->assertForbidden();

        // El runner DAST toma la API (con la cabecera de prueba) y el de nube, la nube (con sus credenciales).
        $super = $this->withMfa(User::factory()->create(['is_platform_admin' => true]));
        $dastToken = $this->actingAs($super)->postJson('/api/plataforma/runners', ['name' => 'runner-dast', 'kind' => 'dast'])->assertCreated()->json('data.token');
        $cloudToken = $this->postJson('/api/plataforma/runners', ['name' => 'runner-nube', 'kind' => 'nube'])->assertCreated()->json('data.token');
        $job = $this->runner($dastToken)->postJson('/api/runner/trabajo')->assertOk()->json('data');
        $this->assertSame('api', $job['source']['type']);
        $this->assertSame('Bearer prueba.usuario.token', $job['source']['auth_header']);
        $this->runner($dastToken)->get("/api/runner/trabajos/{$job['id']}/archivo")->assertOk();
        $cloud = $this->runner($cloudToken)->postJson('/api/runner/trabajo')->assertOk()->json('data');
        $this->assertSame(['type' => 'nube', 'provider' => 'aws'], array_intersect_key($cloud['source'], ['type' => 1, 'provider' => 1]));
        $this->assertSame('AKIAEJEMPLO1234567', $cloud['source']['credentials']['access_key_id']);
        $this->runner($dastToken)->getJson('/api/runner/reglas?conjunto=datos')->assertOk()->assertSee('tfa.pii.tarjeta');
    }

    public function test_results_from_mobsf_prowler_and_personal_data_are_ingested_masked(): void
    {
        $this->postJson('/api/proyectos/PCL/seguridad/activos', ['kind' => 'repo', 'ref' => 'https://github.com/pcl/portal', 'criticality' => 'alta', 'branch' => 'main'])->assertCreated();
        $repo = (int) $this->asSystem(fn () => SecAsset::where('kind', 'repo')->value('id'));
        $this->upload($repo, ['opengrep.sarif'])->assertSuccessful();
        $this->upload($repo, ['pii-opengrep.sarif'])->assertSuccessful();
        // La corrida de datos personales es otro motor: no cierra la inyección SQL de Opengrep (ni al revés).
        $this->assertTrue($this->asSystem(fn () => Finding::where('cwe', 'CWE-89')->whereIn('status', Finding::OPEN)->exists()));
        $this->upload($repo, ['opengrep.sarif'])->assertSuccessful();
        $this->assertSame(6, $this->asSystem(fn () => Finding::where('engine', 'datos')->whereIn('status', Finding::OPEN)->count()));
        $pii = $this->asSystem(fn () => Finding::where('category', 'datos')->get());
        // 7 resultados del motor real; la tarjeta que no pasa Luhn se descarta.
        $this->assertCount(6, $pii);
        $card = $pii->firstWhere('rule_id', 'tfa.pii.tarjeta');
        $this->assertSame('critica', $card->severity);
        $this->assertSame('4111••••', $card->snippet);
        $this->assertSame('alta', $pii->first(fn ($f) => str_contains((string) $f->file, 'app.log'))->severity);
        $this->assertSame('media', $pii->firstWhere('rule_id', 'tfa.pii.dni')->severity);
        $this->assertSame('a•••@gmail.com', $pii->first(fn ($f) => $f->rule_id === 'tfa.pii.correo' && str_contains((string) $f->file, 'fixtures'))->snippet);
        $all = $this->asSystem(fn () => Finding::where('category', 'datos')->pluck('snippet')->implode(' '));
        foreach (['45873210', '4111 1111 1111 1111', 'jose.perez', '987 654 321', '10458732101'] as $raw) {
            $this->assertStringNotContainsString($raw, $all);
        }
        $this->assertTrue(ResultParser::luhn('4111111111111111'));
        $this->assertFalse(ResultParser::luhn('4111111111111112'));

        $movil = (int) $this->postJson('/api/proyectos/PCL/seguridad/activos', ['kind' => 'movil', 'ref' => 'reservas-1.0.apk', 'criticality' => 'media'])->assertCreated()->json('data.id');
        $this->upload($movil, ['mobsf.json'])->assertSuccessful();
        $nube = (int) $this->postJson('/api/proyectos/PCL/seguridad/activos', ['kind' => 'nube', 'ref' => 'aws:123456789012', 'criticality' => 'alta'])->assertCreated()->json('data.id');
        $this->upload($nube, ['prowler.ocsf.json'])->assertSuccessful();
        $this->assertSame(3, $this->asSystem(fn () => Finding::where('category', 'movil')->count()));
        $this->assertSame(3, $this->asSystem(fn () => Finding::where('category', 'nube')->count())); // el PASS no cuenta

        $cov = $this->getJson('/api/proyectos/PCL/seguridad/cobertura')->assertOk();
        $mobile = collect($cov->json('data.movil.categories'))->keyBy('code');
        $this->assertSame(1, $mobile['MASVS-STORAGE']['findings']);
        $this->assertSame(1, $mobile['MASVS-NETWORK']['findings']);
        $this->assertSame('sin_hallazgos', $mobile['MASVS-CRYPTO']['state']);
        $groups = collect($cov->json('data.nube.groups'))->keyBy('title');
        $this->assertSame(2, $groups['El bucket S3 tiene acceso público']['findings']);
        $this->assertCount(6, $cov->json('data.datos'));
        $this->assertStringNotContainsString('45873210', $cov->getContent());

        $client = $this->addToProject('cliente');
        $this->actingInOrg($client, $this->org)->getJson('/api/proyectos/PCL/seguridad/cobertura')->assertForbidden();
    }

    public function test_open_findings_suggest_failing_controls_in_audits(): void
    {
        $this->postJson('/api/proyectos/PCL/seguridad/activos', ['kind' => 'repo', 'ref' => 'https://github.com/pcl/portal', 'criticality' => 'alta', 'branch' => 'main'])->assertCreated();
        $asset = (int) $this->asSystem(fn () => SecAsset::value('id'));
        $this->upload($asset, ['opengrep.sarif'])->assertSuccessful();
        $sqli = $this->asSystem(fn () => Finding::where('cwe', 'CWE-89')->count());
        $this->assertGreaterThan(0, $sqli);

        $auditor = $this->addToProject('auditor');
        $reviewer = $this->addToProject('revisor_auditoria');
        $id = $this->actingInOrg($auditor, $this->org)->postJson('/api/auditorias', [
            'project_id' => $this->asSystem(fn () => Project::where('key', 'PCL')->value('id')), 'title' => 'Prueba', 'client_name' => 'Andina',
            'auditor_id' => $auditor->id, 'reviewer_id' => $reviewer->id, 'asset_ids' => [$asset],
            'standards' => [['id' => $this->asSystem(fn () => AuditStandard::where('code', 'OWASP10')->value('id'))]],
        ])->assertCreated()->json('data.id');
        $rows = collect($this->getJson("/api/auditorias/{$id}/controles")->assertOk()->json('data.controls'))->keyBy('code');
        $this->assertSame('no_cumple', $rows['A03']['suggestion']['result']);
        $this->assertStringContainsString('hallazgo', $rows['A03']['suggestion']['reason']);
        $this->assertNull($rows['A10']['suggestion']);
        $this->assertSame('pendiente', $rows['A03']['result']); // solo sugiere: no evalúa
    }

    private function gateState(): string
    {
        $gates = collect($this->getJson('/api/proyectos/PCL/ciclo')->assertOk()->json('data.phases'))->flatMap(fn ($p) => $p['gates']);

        return $gates->firstWhere('check_key', 'threat_model')['state'];
    }

    private function upload(int $assetId, array $names)
    {
        $files = array_map(fn ($n) => UploadedFile::fake()->createWithContent($n, (string) file_get_contents(base_path("tests/fixtures/security/{$n}"))), $names);

        return $this->post('/api/proyectos/PCL/seguridad/escaneos/subir', ['asset_id' => $assetId, 'files' => $files], ['Accept' => 'application/json']);
    }

    private function runner(string $token): static
    {
        $this->flushSession();
        app('auth')->forgetGuards();

        return $this->withHeaders(['Authorization' => "Bearer {$token}", 'Accept' => 'application/json', 'Origin' => '', 'Referer' => '']);
    }

    private function addToProject(string $roleKey): User
    {
        $user = $this->makeMember($this->org, 'usuario');
        $role = $this->asSystem(fn () => Role::where('org_id', $this->org->id)->where('scope', 'project')->where('key', $roleKey)->value('id'));
        $this->actingInOrg($this->leader, $this->org)->postJson('/api/proyectos/PCL/equipo', ['email' => $user->email, 'role_id' => $role])->assertCreated();

        return $user;
    }

    private function withMfa(User $user): User
    {
        $mfa = app(MfaService::class);
        $mfa->enable($user, Totp::code($mfa->start($user), intdiv(time(), 30)));

        return $user->fresh();
    }
}

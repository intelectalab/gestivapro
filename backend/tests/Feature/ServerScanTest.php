<?php

namespace Tests\Feature;

use App\Models\CiToken;
use App\Models\Finding;
use App\Models\Organization;
use App\Models\Project;
use App\Models\Role;
use App\Models\ScanJob;
use App\Models\ScanProfile;
use App\Models\SecAsset;
use App\Models\User;
use App\Support\Auth\MfaService;
use App\Support\Auth\Totp;
use App\Support\Delivery\DeliverySettings;
use App\Support\Ops\PlatformMode;
use Database\Factories\UserFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * D-SRV-1 a D-SRV-7 · Revisión de servidores: activo «servidor» (nombre o IP pública), desde fuera con el runner
 * «servidores» (naabu y Nuclei, con carta y verificación, suave o completa con política) y desde dentro con el
 * script (Trivy y Lynis subidos con el token del CI).
 */
class ServerScanTest extends TestCase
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

    private function server(string $ref = 'api.pagos-pcl.pe'): int
    {
        return (int) $this->postJson('/api/proyectos/PCL/seguridad/activos', ['kind' => 'servidor', 'ref' => $ref, 'criticality' => 'alta', 'environment' => 'produccion'])->assertCreated()->json('data.id');
    }

    private function letter(int $id): void
    {
        $pdf = UploadedFile::fake()->createWithContent('carta.pdf', "%PDF-1.7\n% carta firmada\n");
        $this->post("/api/proyectos/PCL/seguridad/activos/{$id}/carta", ['file' => $pdf, 'expires_on' => now()->addMonth()->toDateString()], ['Accept' => 'application/json'])->assertOk();
    }

    /** @param  array<string, mixed>  $data */
    private function report(array $data): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('servidor.json', (string) json_encode(['gestivapro_server' => $data]));
    }

    public function test_a_server_is_registered_by_public_name_or_ip_and_needs_letter_and_verification(): void
    {
        $id = $this->server();
        $this->assertSame('api.pagos-pcl.pe', $this->asSystem(fn () => SecAsset::find($id)->ref));
        $this->assertSame(['semanal', 1, 2, 60], $this->asSystem(fn () => array_values(ScanProfile::where('asset_id', $id)->first()->only(['schedule', 'run_weekday', 'run_hour', 'timeout_min']))));
        $this->server('203.0.113.10');
        $this->server('[2001:db8::10]');
        foreach (['https://api.pagos-pcl.pe', 'api.pagos-pcl.pe:22', '10.0.0.5', '127.0.0.1', 'localhost', 'base.interno', 'sin punto'] as $bad) {
            $this->postJson('/api/proyectos/PCL/seguridad/activos', ['kind' => 'servidor', 'ref' => $bad, 'criticality' => 'alta'])->assertStatus(422)->assertJsonValidationErrors('ref');
        }

        // Sin carta no se revisa desde fuera; con carta pero sin verificar, tampoco.
        $this->postJson('/api/proyectos/PCL/seguridad/escaneos', ['asset_id' => $id])->assertStatus(422)->assertJsonPath('errors.asset_id.0', fn ($m) => str_contains($m, 'carta de autorización del dueño del servidor'));
        $this->letter($id);
        $this->postJson('/api/proyectos/PCL/seguridad/escaneos', ['asset_id' => $id])->assertStatus(422)->assertJsonPath('errors.asset_id.0', fn ($m) => str_contains($m, 'verificar que el servidor es tuyo'));
        $this->verifyDomain('PCL', $id);

        // La revisión completa es una prueba activa: necesita su política.
        $this->putJson("/api/proyectos/PCL/seguridad/activos/{$id}/perfil", ['engines' => ['naabu', 'nuclei'], 'schedule' => 'semanal', 'run_hour' => 2, 'run_weekday' => 1, 'timeout_min' => 60, 'zap_mode' => 'activo'])->assertOk();
        $this->postJson('/api/proyectos/PCL/seguridad/escaneos', ['asset_id' => $id])->assertStatus(422)->assertJsonPath('errors.asset_id.0', fn ($m) => str_contains($m, 'política'));
        $this->putJson("/api/proyectos/PCL/seguridad/activos/{$id}/perfil", ['engines' => ['naabu', 'nuclei'], 'schedule' => 'semanal', 'run_hour' => 2, 'run_weekday' => 1, 'timeout_min' => 60, 'zap_mode' => 'pasivo'])->assertOk();
        $this->postJson('/api/proyectos/PCL/seguridad/escaneos', ['asset_id' => $id])->assertCreated();
        $job = $this->asSystem(fn () => ScanJob::where('asset_id', $id)->first());
        $this->assertSame([['naabu', 'nuclei'], 'pasivo'], [$job->engines, $job->zap_mode]);
    }

    public function test_only_the_servers_runner_takes_it_and_the_report_becomes_findings(): void
    {
        $id = $this->server();
        $this->letter($id);
        $this->verifyDomain('PCL', $id);
        $this->postJson('/api/proyectos/PCL/seguridad/escaneos', ['asset_id' => $id])->assertCreated();

        $super = $this->withMfa(User::factory()->create(['is_platform_admin' => true]));
        $tokens = [];
        foreach (['codigo', 'dast', 'serv'] as $kind) {
            $tokens[$kind] = $this->actingAs($super)->postJson('/api/plataforma/runners', ['name' => "runner-{$kind}", 'kind' => $kind])->assertCreated()->json('data.token');
        }
        $this->runner($tokens['codigo'])->postJson('/api/runner/trabajo')->assertNoContent();
        $this->runner($tokens['dast'])->postJson('/api/runner/trabajo')->assertNoContent();
        $job = $this->runner($tokens['serv'])->postJson('/api/runner/trabajo')->assertOk()->json('data');
        $this->assertSame(['type' => 'servidor', 'host' => 'api.pagos-pcl.pe', 'intensity' => 'suave', 'ports' => 'top1000', 'rate' => 50],
            array_intersect_key($job['source'], array_flip(['type', 'host', 'intensity', 'ports', 'rate'])));
        $this->assertContains('intrusive', $job['source']['exclude_tags']);

        $report = ['host' => 'api.pagos-pcl.pe', 'completed' => ['naabu', 'nuclei'], 'ports' => [['port' => 22], ['port' => 443], ['port' => 5432], ['port' => 8081]], 'nuclei' => [
            ['template-id' => 'CVE-2024-6387', 'matched-at' => 'api.pagos-pcl.pe:22', 'info' => ['name' => 'OpenSSH regreSSHion', 'severity' => 'critical', 'description' => 'Ejecución remota.', 'remediation' => 'Actualiza OpenSSH.', 'classification' => ['cve-id' => ['cve-2024-6387'], 'cwe-id' => ['cwe-362'], 'cvss-score' => 8.1]]],
            ['template-id' => 'tech-detect', 'matched-at' => 'https://api.pagos-pcl.pe', 'info' => ['name' => 'nginx', 'severity' => 'info']],
        ]];
        $this->runner($tokens['serv'])->post("/api/runner/trabajos/{$job['id']}/resultados", ['status' => 'ok', 'files' => [$this->report($report)]], ['Accept' => 'application/json'])->assertStatus(202);

        $findings = $this->asSystem(fn () => Finding::where('asset_id', $id)->orderBy('id')->get()->keyBy('rule_id'));
        $this->assertSame(['puerto-5432', 'puerto-8081', 'CVE-2024-6387'], $findings->keys()->all(), '22 y 443 son normales; lo informativo no cuenta');
        $this->assertSame(['servidor', 'naabu', 'alta'], [$findings['puerto-5432']->category, $findings['puerto-5432']->engine, $findings['puerto-5432']->severity]);
        $this->assertSame('baja', $findings['puerto-8081']->severity);
        $this->assertSame(['nuclei', 'critica', 'CVE-2024-6387', 'CWE-362'], [$findings['CVE-2024-6387']->engine, $findings['CVE-2024-6387']->severity, $findings['CVE-2024-6387']->cve, $findings['CVE-2024-6387']->cwe]);
        $this->assertSame('terminado', $this->asSystem(fn () => ScanJob::find($job['id'])->status));

        // Si naabu falló, no se cierran los puertos; cuando los dos terminan y ya no están, sí.
        $again = function (array $data) use ($id, $tokens): void {
            $this->actingInOrg($this->leader, $this->org)->postJson('/api/proyectos/PCL/seguridad/escaneos', ['asset_id' => $id])->assertCreated();
            $next = $this->runner($tokens['serv'])->postJson('/api/runner/trabajo')->assertOk()->json('data');
            $this->runner($tokens['serv'])->post("/api/runner/trabajos/{$next['id']}/resultados", ['status' => 'ok', 'files' => [$this->report($data)]], ['Accept' => 'application/json'])->assertStatus(202);
        };
        $again(['host' => 'api.pagos-pcl.pe', 'completed' => ['nuclei'], 'ports' => [], 'nuclei' => []]);
        $this->assertSame(['nuevo', 'nuevo', 'cerrado'], $this->asSystem(fn () => Finding::where('asset_id', $id)->orderBy('id')->pluck('status')->all()));
        $again(['host' => 'api.pagos-pcl.pe', 'completed' => ['naabu', 'nuclei'], 'ports' => [['port' => 443]], 'nuclei' => []]);
        $this->assertSame(['cerrado', 'cerrado', 'cerrado'], $this->asSystem(fn () => Finding::where('asset_id', $id)->orderBy('id')->pluck('status')->all()));
    }

    public function test_the_inside_script_uploads_trivy_and_lynis_with_the_ci_token(): void
    {
        $id = $this->server('203.0.113.10');

        // El script lo baja quien administra la seguridad del proyecto; no lleva ningún token.
        $script = $this->get("/api/proyectos/PCL/seguridad/activos/{$id}/script-servidor")->assertOk()->getContent();
        $this->assertStringContainsString("ASSET='{$id}'", $script);
        $this->assertStringContainsString('lynis audit system', $script);
        $this->assertStringContainsString('trivy rootfs', $script);
        $this->assertStringNotContainsString('tfc_', str_replace("'tfc_…'", '', $script));
        $dev = $this->makeMember($this->org, 'usuario');
        $role = $this->asSystem(fn () => Role::where('org_id', $this->org->id)->where('scope', 'project')->where('key', 'dev')->value('id'));
        $this->postJson('/api/proyectos/PCL/equipo', ['email' => $dev->email, 'role_id' => $role])->assertCreated();
        $this->actingInOrg($dev, $this->org)->get("/api/proyectos/PCL/seguridad/activos/{$id}/script-servidor", ['Accept' => 'application/json'])->assertForbidden();
        $repo = (int) $this->actingInOrg($this->leader, $this->org)->postJson('/api/proyectos/PCL/seguridad/activos', ['kind' => 'repo', 'ref' => 'https://github.com/pcl/portal', 'criticality' => 'alta'])->assertCreated()->json('data.id');
        $this->get("/api/proyectos/PCL/seguridad/activos/{$repo}/script-servidor", ['Accept' => 'application/json'])->assertStatus(422);

        $lynis = "# Lynis Report\nreport_version_major=1\nlynis_version=3.1.7\nhostname=pagos-01\n"
            ."warning[]=SSH-7408|Root puede entrar por SSH|PermitRootLogin=yes|Pon PermitRootLogin no|\n"
            ."suggestion[]=AUTH-9230|Configura la duración mínima de las contraseñas|-|-|\n";
        $trivy = ['SchemaVersion' => 2, 'ArtifactName' => '/', 'ArtifactType' => 'filesystem', 'Results' => [['Target' => 'debian 12.5 (debian)', 'Class' => 'os-pkgs', 'Vulnerabilities' => [
            ['VulnerabilityID' => 'CVE-2024-3094', 'PkgName' => 'xz-utils', 'InstalledVersion' => '5.6.0', 'FixedVersion' => '5.6.1', 'Severity' => 'CRITICAL', 'Title' => 'Puerta trasera en xz'],
        ]]]];
        $plain = 'tfc_'.bin2hex(random_bytes(20));
        $this->asSystem(fn () => CiToken::forceCreate(['org_id' => $this->org->id, 'project_id' => Project::where('key', 'PCL')->value('id'), 'name' => 'Servidor', 'prefix' => substr($plain, 0, 8), 'token_hash' => hash('sha256', $plain), 'expires_at' => now()->addYear()]));
        $this->flushSession();
        app('auth')->forgetGuards();
        $this->withHeaders(['Authorization' => "Bearer {$plain}", 'Accept' => 'application/json', 'Origin' => '', 'Referer' => ''])
            ->post('/api/v1/escaneos', ['asset' => (string) $id, 'files' => [UploadedFile::fake()->createWithContent('trivy.json', (string) json_encode($trivy)), UploadedFile::fake()->createWithContent('lynis-report.dat', $lynis)]])
            ->assertStatus(202);

        $job = $this->asSystem(fn () => ScanJob::where('asset_id', $id)->first());
        $this->assertSame(['servidor', 'terminado'], [$job->source, $job->status]);
        $findings = $this->asSystem(fn () => Finding::where('asset_id', $id)->orderBy('id')->get(['engine', 'rule_id', 'severity', 'category', 'location', 'fixed_version'])->toArray());
        $this->assertSame([
            ['trivy', 'CVE-2024-3094', 'critica', 'sca', '5.6.1'],
            ['lynis', 'SSH-7408', 'media', 'servidor', 'pagos-01 · PermitRootLogin=yes'],
            ['lynis', 'AUTH-9230', 'baja', 'servidor', 'pagos-01'],
        ], array_map(fn ($f) => [$f['engine'], $f['rule_id'], $f['severity'], $f['category'], $f['engine'] === 'trivy' ? $f['fixed_version'] : $f['location']], $findings));
    }

    /** D-CARTA-1 a D-CARTA-4 · La carta es opcional: la decide el Administrador; la verificación se pide siempre. */
    public function test_the_admin_can_stop_asking_for_the_letter_but_verification_is_still_required(): void
    {
        $id = $this->server();
        $site = (int) $this->postJson('/api/proyectos/PCL/seguridad/activos', ['kind' => 'url', 'ref' => 'https://qa.pagos-pcl.pe', 'criticality' => 'alta'])->assertCreated()->json('data.id');

        // De fábrica, en modo comercial, se pide la carta.
        $admin = $this->withMfa($this->makeMember($this->org, 'admin'));
        $delivery = $this->actingInOrg($admin, $this->org)->getJson('/api/org/configuracion')->json('data.delivery');
        $this->assertSame([null, true], [$delivery['require_letter'], $delivery['letter_default']]);
        $this->actingInOrg($this->leader, $this->org)->postJson('/api/proyectos/PCL/seguridad/escaneos', ['asset_id' => $id])->assertStatus(422)->assertJsonPath('errors.asset_id.0', fn ($m) => str_contains($m, 'carta'));

        // El Administrador la apaga: queda en la bitácora y deja de pedirse para servidores y sitios.
        $this->actingInOrg($admin, $this->org)->putJson('/api/org/seguridad-entrega', ['require_letter' => false] + $delivery)->assertOk();
        $this->assertSame(false, $this->getJson('/api/org/configuracion')->json('data.delivery.require_letter'));
        $this->assertSame(1, $this->asSystem(fn () => DB::table('audit_logs')->where('action', 'settings.delivery')->count()));
        DeliverySettings::forget();
        $this->actingInOrg($this->leader, $this->org);
        $row = collect($this->getJson('/api/proyectos/PCL/seguridad/activos')->json('data.assets'))->firstWhere('id', $id);
        $this->assertSame(['has' => false, 'valid' => true, 'required' => false], array_intersect_key($row['authorization'], array_flip(['has', 'valid', 'required'])));

        // Sin carta, pero la verificación sigue siendo obligatoria (servidor y sitio).
        $this->postJson('/api/proyectos/PCL/seguridad/escaneos', ['asset_id' => $id])->assertStatus(422)->assertJsonPath('errors.asset_id.0', fn ($m) => str_contains($m, 'verificar que el servidor es tuyo'));
        $this->postJson('/api/proyectos/PCL/seguridad/escaneos', ['asset_id' => $site])->assertStatus(422)->assertJsonPath('errors.asset_id.0', fn ($m) => str_contains($m, 'verificar el dominio'));
        $this->verifyDomain('PCL', $id);
        $this->postJson('/api/proyectos/PCL/seguridad/escaneos', ['asset_id' => $id])->assertCreated();

        // La revisión completa sigue pidiendo su política.
        $other = $this->server('api2.pagos-pcl.pe');
        $this->verifyDomain('PCL', $other);
        $this->putJson("/api/proyectos/PCL/seguridad/activos/{$other}/perfil", ['engines' => ['naabu', 'nuclei'], 'schedule' => 'manual', 'run_hour' => 2, 'run_weekday' => 1, 'timeout_min' => 60, 'zap_mode' => 'activo'])->assertOk();
        $this->postJson('/api/proyectos/PCL/seguridad/escaneos', ['asset_id' => $other])->assertStatus(422)->assertJsonPath('errors.asset_id.0', fn ($m) => str_contains($m, 'política'));

        // Si vuelve a «según el modo», en modo interno tampoco se pide; en comercial, sí.
        $this->actingInOrg($admin, $this->org)->putJson('/api/org/seguridad-entrega', ['require_letter' => null] + $delivery)->assertOk();
        DeliverySettings::forget();
        PlatformMode::set('interna', null);
        $this->assertFalse($this->asSystem(fn () => SecAsset::find($id)->letterRequired()));
        PlatformMode::set('saas', null);
        $this->assertTrue($this->asSystem(fn () => SecAsset::find($id)->letterRequired()));

        // Un líder no cambia esta casilla.
        $this->actingInOrg($this->leader, $this->org)->putJson('/api/org/seguridad-entrega', ['require_letter' => false] + $delivery)->assertForbidden();
    }

    /** Llave de host ed25519 de prueba («ssh-ed25519 AAAA…») y su huella SHA256 como la muestra ssh-keygen. */
    private function hostKey(string $seed): array
    {
        $blob = pack('N', 11).'ssh-ed25519'.pack('N', 32).hash('sha256', $seed, true);

        return ['ssh-ed25519 '.base64_encode($blob), 'SHA256:'.rtrim(base64_encode(hash('sha256', $blob, true)), '=')];
    }

    public function test_ssh_access_is_saved_with_mfa_tested_by_the_runner_and_needs_the_confirmed_fingerprint(): void
    {
        $id = $this->server();
        $this->letter($id);
        $this->verifyDomain('PCL', $id);
        $mfa = app(MfaService::class);
        $secret = $mfa->start($this->leader);
        $mfa->enable($this->leader, Totp::code($secret, intdiv(time(), 30) - 1));
        $key = "-----BEGIN OPENSSH PRIVATE KEY-----\nb3BlbnNzaC1rZXktdjEAAAAABG5vbmUAAAAEbm9uZQ\n-----END OPENSSH PRIVATE KEY-----";
        $base = ['user' => 'gestivapro', 'port' => 2222, 'method' => 'llave', 'private_key' => $key];

        // Nunca root, ni una llave con frase; sin el código correcto no se guarda.
        $this->putJson("/api/proyectos/PCL/seguridad/activos/{$id}/credenciales", ['user' => 'root', 'code' => '000000'] + $base)->assertStatus(422)->assertJsonValidationErrors('user');
        $this->putJson("/api/proyectos/PCL/seguridad/activos/{$id}/credenciales", ['private_key' => str_replace('b3Bl', "Proc-Type: 4,ENCRYPTED\nb3Bl", $key), 'code' => '000000'] + $base)->assertStatus(422)->assertJsonValidationErrors('private_key');
        $this->putJson("/api/proyectos/PCL/seguridad/activos/{$id}/credenciales", ['code' => '000000'] + $base)->assertStatus(422)->assertJsonValidationErrors('code');
        $this->putJson("/api/proyectos/PCL/seguridad/activos/{$id}/credenciales", ['code' => Totp::code($secret, intdiv(time(), 30))] + $base)->assertOk();
        $row = collect($this->getJson('/api/proyectos/PCL/seguridad/activos')->assertOk()->json('data.assets'))->firstWhere('id', $id);
        $this->assertSame(['has' => true, 'user' => 'gestivapro', 'port' => 2222, 'method' => 'llave', 'fingerprint' => null], array_intersect_key($row['ssh'], array_flip(['has', 'user', 'port', 'method', 'fingerprint'])));
        $this->assertStringNotContainsString('b3BlbnNzaC1r', $this->getJson('/api/proyectos/PCL/seguridad/activos')->getContent());
        $this->assertSame(1, $this->asSystem(fn () => DB::table('audit_logs')->where('action', 'security.ssh')->count()));

        // Sin huella confirmada no se revisa por SSH.
        $this->putJson("/api/proyectos/PCL/seguridad/activos/{$id}/perfil", ['engines' => ['ssh'], 'schedule' => 'manual', 'run_hour' => 2, 'run_weekday' => 1, 'timeout_min' => 60, 'zap_mode' => 'pasivo'])->assertOk();
        $this->postJson('/api/proyectos/PCL/seguridad/escaneos', ['asset_id' => $id])->assertStatus(422)->assertJsonPath('errors.asset_id.0', fn ($m) => str_contains($m, 'confirma la huella'));

        // «Probar conexión»: solo la toma un runner de servidores 1.5.0, con el acceso solo en ese trabajo.
        $testJob = (int) $this->postJson("/api/proyectos/PCL/seguridad/activos/{$id}/ssh/probar")->assertCreated()->json('data.id');
        $super = $this->withMfa(User::factory()->create(['is_platform_admin' => true]));
        $serv = $this->actingAs($super)->postJson('/api/plataforma/runners', ['name' => 'runner-serv', 'kind' => 'serv'])->assertCreated()->json('data.token');
        $this->runner($serv)->withHeader('X-Runner-Version', '1.4.0')->postJson('/api/runner/trabajo')->assertNoContent();
        $job = $this->runner($serv)->withHeader('X-Runner-Version', '1.5.0')->postJson('/api/runner/trabajo')->assertOk()->json('data');
        $this->assertSame([$testJob, ['ssh_prueba']], [$job['id'], $job['engines']]);
        $this->assertSame(['user' => 'gestivapro', 'port' => 2222, 'method' => 'llave', 'host_key' => null], array_diff_key($job['source']['ssh'], ['private_key' => 1]));
        $this->assertStringContainsString('OPENSSH PRIVATE KEY', $job['source']['ssh']['private_key']);

        // La consola nunca guarda una llave, aunque el runner la mande.
        $this->runner($serv)->postJson("/api/runner/trabajos/{$testJob}/registro", ['lines' => ['$ ssh-keyscan -p 2222 api.pagos-pcl.pe', '-----BEGIN OPENSSH PRIVATE KEY----- abc -----END OPENSSH PRIVATE KEY-----']])->assertOk();
        $log = $this->asSystem(fn () => ScanJob::find($testJob)->log);
        $this->assertStringContainsString('$ ssh-keyscan', $log);
        $this->assertStringNotContainsString('BEGIN OPENSSH PRIVATE KEY', $log);

        [$hostKey, $fingerprint] = $this->hostKey('servidor-1');
        $test = UploadedFile::fake()->createWithContent('ssh-prueba.json', (string) json_encode(['gestivapro_ssh_test' => ['host_key' => $hostKey, 'connected' => true, 'user' => 'gestivapro', 'os' => 'Debian GNU/Linux 12']]));
        $this->runner($serv)->post("/api/runner/trabajos/{$testJob}/resultados", ['status' => 'ok', 'files' => [$test]], ['Accept' => 'application/json'])->assertStatus(202);
        $this->assertSame('terminado', $this->asSystem(fn () => ScanJob::find($testJob)->status));
        $this->actingInOrg($this->leader, $this->org);
        $row = collect($this->getJson('/api/proyectos/PCL/seguridad/activos')->json('data.assets'))->firstWhere('id', $id);
        $this->assertSame([$fingerprint, true, false], [$row['ssh']['pending']['fingerprint'], $row['ssh']['pending']['connected'], $row['ssh']['pending']['changed']]);
        $this->assertStringContainsString($fingerprint, $this->getJson("/api/proyectos/PCL/seguridad/escaneos/{$testJob}")->json('data.log'));

        // Se confirma solo la huella que se vio; luego la revisión por SSH lleva esa llave de host fija.
        Cache::flush(); // el límite de 10 pedidos por minuto se comparte por persona
        $this->postJson("/api/proyectos/PCL/seguridad/activos/{$id}/ssh/huella", ['fingerprint' => 'SHA256:otra'])->assertStatus(422);
        $this->postJson("/api/proyectos/PCL/seguridad/activos/{$id}/ssh/huella", ['fingerprint' => $fingerprint])->assertOk();
        $scan = (int) $this->postJson('/api/proyectos/PCL/seguridad/escaneos', ['asset_id' => $id])->assertCreated()->json('data.id');
        $job = $this->runner($serv)->withHeader('X-Runner-Version', '1.5.0')->postJson('/api/runner/trabajo')->assertOk()->json('data');
        $this->assertSame([$scan, ['ssh'], $hostKey], [$job['id'], $job['engines'], $job['source']['ssh']['host_key']]);

        $this->runner($serv)->post("/api/runner/trabajos/{$scan}/resultados", ['status' => 'fallo', 'error' => 'fin de la prueba'], ['Accept' => 'application/json'])->assertSuccessful();

        // Si una prueba nueva ve otra llave, queda marcada como cambiada y la confirmada no cambia sola.
        $this->actingInOrg($this->leader, $this->org)->postJson("/api/proyectos/PCL/seguridad/activos/{$id}/ssh/probar")->assertCreated();
        $next = $this->runner($serv)->withHeader('X-Runner-Version', '1.5.0')->postJson('/api/runner/trabajo')->assertOk()->json('data');
        [$otherKey] = $this->hostKey('impostor');
        $this->runner($serv)->post("/api/runner/trabajos/{$next['id']}/resultados", ['status' => 'ok', 'files' => [UploadedFile::fake()->createWithContent('ssh-prueba.json', (string) json_encode(['gestivapro_ssh_test' => ['host_key' => $otherKey, 'connected' => false, 'error' => 'la huella del servidor cambió']]))]], ['Accept' => 'application/json'])->assertStatus(202);
        $asset = $this->asSystem(fn () => SecAsset::find($id));
        $this->assertTrue($asset->meta['ssh_pending']['changed']);
        $this->assertSame($fingerprint, $asset->meta['ssh_host']['fingerprint']);

        // El formato de la prueba de conexión no se acepta desde el CI.
        $plain = 'tfc_'.bin2hex(random_bytes(20));
        $this->asSystem(fn () => CiToken::forceCreate(['org_id' => $this->org->id, 'project_id' => Project::where('key', 'PCL')->value('id'), 'name' => 'CI', 'prefix' => substr($plain, 0, 8), 'token_hash' => hash('sha256', $plain), 'expires_at' => now()->addYear()]));
        $this->flushSession();
        app('auth')->forgetGuards();
        $ci = $this->withHeaders(['Authorization' => "Bearer {$plain}", 'Accept' => 'application/json', 'Origin' => '', 'Referer' => ''])
            ->post('/api/v1/escaneos', ['asset' => (string) $id, 'files' => [UploadedFile::fake()->createWithContent('ssh-prueba.json', (string) json_encode(['gestivapro_ssh_test' => ['host_key' => $otherKey, 'connected' => true]]))]])->assertStatus(202);
        $this->assertSame('fallo', $this->asSystem(fn () => ScanJob::find($ci->json('data.scan'))->status));

        // Un desarrollador no guarda ni prueba el acceso.
        $dev = $this->makeMember($this->org, 'usuario');
        $role = $this->asSystem(fn () => Role::where('org_id', $this->org->id)->where('scope', 'project')->where('key', 'dev')->value('id'));
        $this->actingInOrg($this->leader, $this->org)->postJson('/api/proyectos/PCL/equipo', ['email' => $dev->email, 'role_id' => $role])->assertCreated();
        $this->actingInOrg($dev, $this->org)->putJson("/api/proyectos/PCL/seguridad/activos/{$id}/credenciales", ['code' => '000000'] + $base)->assertForbidden();
        $this->postJson("/api/proyectos/PCL/seguridad/activos/{$id}/ssh/probar")->assertForbidden();
    }

    public function test_ssh_access_without_an_authenticator_is_confirmed_with_the_account_password(): void
    {
        $id = $this->server();
        $url = "/api/proyectos/PCL/seguridad/activos/{$id}/credenciales";
        $base = ['user' => 'gestivapro', 'port' => 22, 'method' => 'contrasena', 'password' => 'clave-del-servidor-1'];
        $this->actingInOrg($this->leader, $this->org);

        // Sin nada o con la contraseña equivocada no se guarda; root se sigue rechazando.
        $this->putJson($url, $base)->assertStatus(422)->assertJsonValidationErrors('account_password');
        $this->putJson($url, ['account_password' => 'otra-contraseña'] + $base)->assertStatus(422)->assertJsonValidationErrors('account_password');
        $this->putJson($url, ['user' => 'root', 'account_password' => UserFactory::PASSWORD] + $base)->assertStatus(422)->assertJsonValidationErrors('user');
        $this->assertSame(1, $this->asSystem(fn () => DB::table('audit_logs')->where('action', 'security.ssh_password_failed')->count()));

        $this->putJson($url, ['account_password' => UserFactory::PASSWORD] + $base)->assertOk();
        $this->putJson($url, ['remove' => true])->assertStatus(422)->assertJsonValidationErrors('account_password');
        $this->putJson($url, ['remove' => true, 'account_password' => UserFactory::PASSWORD])->assertOk();

        // Quien tiene segundo factor no puede saltárselo con la contraseña.
        $mfa = app(MfaService::class);
        $mfa->enable($this->leader, Totp::code($mfa->start($this->leader), intdiv(time(), 30)));
        $this->actingInOrg($this->leader->fresh(), $this->org)->putJson($url, ['account_password' => UserFactory::PASSWORD] + $base)->assertStatus(422)->assertJsonValidationErrors('code');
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

    private function withMfa(User $user): User
    {
        $mfa = app(MfaService::class);
        $mfa->enable($user, Totp::code($mfa->start($user), intdiv(time(), 30)));

        return $user->fresh();
    }
}

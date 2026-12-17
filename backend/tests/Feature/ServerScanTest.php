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
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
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

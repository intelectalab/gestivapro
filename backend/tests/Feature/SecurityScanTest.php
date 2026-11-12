<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\CiToken;
use App\Models\Finding;
use App\Models\Organization;
use App\Models\Project;
use App\Models\Role;
use App\Models\ScanArtifact;
use App\Models\ScanJob;
use App\Models\SecAsset;
use App\Models\User;
use App\Support\Auth\MfaService;
use App\Support\Auth\Totp;
use App\Support\Security\ResultParser;
use App\Support\Tenancy\OrgContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * S4 · Seguridad: activos, carta de autorización, resultados del CI y subidos a mano, hallazgos
 * consolidados (nuevo, repetido, cerrado, reabierto), secretos que nunca se guardan, prioridad con
 * EPSS y KEV, runners (de plataforma y de organización) y ataques: tokens ajenos, vencidos o revocados,
 * activos de otro proyecto, archivos dañados, nombres con «../» y trabajos de otro runner.
 */
class SecurityScanTest extends TestCase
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
        $this->postJson('/api/proyectos/PCL/seguridad/activos', ['kind' => 'repo', 'ref' => 'https://github.com/pcl/portal-pagos', 'criticality' => 'alta'])->assertCreated();
    }

    // ---------- Activos y carta ----------

    public function test_asset_references_are_checked_and_web_scans_need_a_valid_letter(): void
    {
        $this->postJson('/api/proyectos/PCL/seguridad/activos', ['kind' => 'repo', 'ref' => 'file:///etc/passwd', 'criticality' => 'alta'])->assertStatus(422);
        $this->postJson('/api/proyectos/PCL/seguridad/activos', ['kind' => 'url', 'ref' => 'javascript:alert(1)', 'criticality' => 'alta'])->assertStatus(422);
        $this->postJson('/api/proyectos/PCL/seguridad/activos', ['kind' => 'image', 'ref' => 'pcl/api:1.0', 'name' => null, 'criticality' => 'baja'])->assertCreated(); // sin nombre: se usa la referencia
        $id = $this->postJson('/api/proyectos/PCL/seguridad/activos', ['kind' => 'url', 'ref' => 'https://qa.pagos-pcl.pe', 'criticality' => 'alta', 'environment' => 'qa'])->assertCreated()->json('data.id');

        // Sin carta, ZAP no corre.
        $this->postJson('/api/proyectos/PCL/seguridad/escaneos', ['asset_id' => $id])->assertStatus(422)->assertJsonPath('errors.asset_id.0', 'Falta la carta de autorización del dueño del sitio: sin ella no se usa ZAP.');

        // Un archivo que dice ser PDF pero no lo es, no sirve.
        $fake = UploadedFile::fake()->createWithContent('carta.pdf', '<?php echo "no soy un pdf";');
        $this->post("/api/proyectos/PCL/seguridad/activos/{$id}/carta", ['file' => $fake, 'expires_on' => now()->addMonth()->toDateString()], ['Accept' => 'application/json'])->assertStatus(422)->assertJsonPath('errors.file.0', 'El archivo no es un PDF.');

        $pdf = UploadedFile::fake()->createWithContent('carta.pdf', "%PDF-1.7\n% carta firmada\n");
        $this->post("/api/proyectos/PCL/seguridad/activos/{$id}/carta", ['file' => $pdf, 'expires_on' => now()->addMonth()->toDateString()], ['Accept' => 'application/json'])->assertOk();
        // S26: con carta pero sin verificar el dominio, tampoco.
        $this->postJson('/api/proyectos/PCL/seguridad/escaneos', ['asset_id' => $id])->assertStatus(422)->assertJsonPath('errors.asset_id.0', fn (string $m) => str_contains($m, 'verificar el dominio'));
        $this->verifyDomain('PCL', $id);
        $this->postJson('/api/proyectos/PCL/seguridad/escaneos', ['asset_id' => $id])->assertCreated();
        $this->postJson('/api/proyectos/PCL/seguridad/escaneos', ['asset_id' => $id])->assertStatus(422); // ya hay uno en cola
        $this->assertTrue($this->asSystem(fn () => AuditLog::where('action', 'security.authorization')->exists()));
    }

    public function test_permissions_by_role(): void
    {
        $dev = $this->addToProject('dev');
        $client = $this->addToProject('cliente');
        $asset = $this->assetId();

        $this->actingInOrg($dev, $this->org)->getJson('/api/proyectos/PCL/seguridad')->assertOk();
        $this->postJson('/api/proyectos/PCL/seguridad/activos', ['kind' => 'repo', 'ref' => 'https://github.com/pcl/otro', 'criticality' => 'baja'])->assertForbidden();
        $this->postJson('/api/proyectos/PCL/seguridad/ci/tokens', ['name' => 'CI'])->assertForbidden();
        $this->upload([$this->fixture('opengrep.sarif')], $asset)->assertStatus(202);

        $this->actingInOrg($client, $this->org)->getJson('/api/proyectos/PCL/seguridad')->assertForbidden();
        $this->getJson('/api/proyectos/PCL/seguridad/escaneos')->assertForbidden();
    }

    public function test_another_organization_cannot_see_assets_or_findings(): void
    {
        $this->sendFromCi([$this->fixture('opengrep.sarif')])->assertStatus(202);
        $other = $this->makeOrg('andina');
        $outsider = $this->makeMember($other, 'admin');

        $this->actingInOrg($outsider, $other)->getJson('/api/proyectos/PCL/seguridad')->assertNotFound();
        $this->getJson('/api/proyectos/PCL/seguridad/activos')->assertNotFound();
        app(OrgContext::class)->setOrg($other->id);
        $this->assertSame([], DB::select('select id from findings'));
        $this->assertSame([], DB::select('select id from sec_assets'));
        $this->assertSame([], DB::select('select id from ci_tokens'));
    }

    // ---------- Resultados del CI ----------

    public function test_ci_results_become_findings_and_repeated_scans_are_consolidated(): void
    {
        $this->sendFromCi([$this->fixture('opengrep.sarif'), $this->fixture('trivy.json'), $this->fixture('sbom.cdx.json')], ['commit' => 'a1f9c2e', 'branch' => 'main'])->assertStatus(202);

        $job = $this->asSystem(fn () => ScanJob::latest('id')->first());
        $this->assertSame('terminado', $job->status);
        $this->assertSame(5, $job->summary['nuevos']); // 2 de Opengrep + 2 vulnerabilidades + 1 secreto de Trivy
        $this->assertSame(2, $job->summary['componentes']);
        $sql = $this->asSystem(fn () => Finding::where('rule_id', 'like', '%tainted-sql%')->first());
        $this->assertSame('app/Pagos/Buscar.php', $sql->file); // sin la carpeta del CI
        $this->assertSame('CWE-89', $sql->cwe);
        $this->assertSame('critica', $sql->priority); // severidad alta (8,8) + activo de criticidad alta
        $this->assertSame('app/Auth/Legacy.php', $this->asSystem(fn () => Finding::where('rule_id', 'like', '%md5%')->value('file'))); // sin «../»

        // Segundo envío: Opengrep ya no ve el MD5 → se cierra; lo demás se repite.
        $sarif = json_decode(file_get_contents($this->fixturePath('opengrep.sarif')), true);
        unset($sarif['runs'][0]['results'][1]);
        $this->sendFromCi([UploadedFile::fake()->createWithContent('opengrep.sarif', json_encode($sarif))])->assertStatus(202);
        $second = $this->asSystem(fn () => ScanJob::latest('id')->first());
        $this->assertEquals(['nuevos' => 0, 'repetidos' => 1, 'cerrados' => 1], array_intersect_key($second->summary, array_flip(['nuevos', 'repetidos', 'cerrados'])));
        $this->assertSame('nuevo', $this->asSystem(fn () => $sql->fresh())->status);
        $this->assertSame(3, $this->asSystem(fn () => Finding::where('engine', 'trivy')->where('status', 'nuevo')->count())); // Trivy no se envió: no se cierra lo suyo

        // Si el MD5 vuelve a aparecer, se reabre.
        $this->sendFromCi([$this->fixture('opengrep.sarif')])->assertStatus(202);
        $md5 = $this->asSystem(fn () => Finding::where('rule_id', 'like', '%md5%')->first());
        $this->assertSame('nuevo', $md5->status);
        $this->assertSame(1, $md5->reopened_count);
    }

    public function test_secrets_are_never_stored(): void
    {
        $this->sendFromCi([$this->fixture('gitleaks.sarif'), $this->fixture('trivy.json')])->assertStatus(202);

        $dump = json_encode($this->asSystem(fn () => Finding::all()->toArray()));
        $this->assertStringNotContainsString('AKIAIOSFODNN7EXAMPLE', $dump);
        $this->assertStringNotContainsString('sk_test_TFAEJEMPLOFALSO', $dump);
        foreach ($this->asSystem(fn () => ScanArtifact::all()) as $artifact) {
            $raw = Storage::disk('local')->get($artifact->path);
            $this->assertStringNotContainsString('AKIAIOSFODNN7EXAMPLE', $raw, 'El archivo original guardado no debe traer el secreto.');
            $this->assertStringNotContainsString('sk_test_TFAEJEMPLOFALSO', $raw);
        }
        $this->assertSame(2, $this->asSystem(fn () => Finding::where('category', 'secreto')->count()));
    }

    public function test_ci_tokens_are_scoped_and_can_be_revoked(): void
    {
        $token = $this->postJson('/api/proyectos/PCL/seguridad/ci/tokens', ['name' => 'GitHub Actions'])->assertCreated()->json('data.token');
        $this->assertStringStartsWith('tfc_', $token);
        $this->assertStringNotContainsString($token, $this->getJson('/api/proyectos/PCL/seguridad/ci')->getContent());
        $this->assertSame(hash('sha256', $token), $this->asSystem(fn () => DB::table('ci_tokens')->value('token_hash')));

        // Otro proyecto de la misma organización: el token de PCL no sirve para él.
        $this->postJson('/api/proyectos', ['name' => 'Otro', 'key' => 'OTRO', 'template' => 'kanban', 'lifecycle' => 'agil', 'visibility' => 'privado'])->assertCreated();
        $other = $this->postJson('/api/proyectos/OTRO/seguridad/activos', ['kind' => 'repo', 'ref' => 'https://github.com/pcl/otro', 'criticality' => 'baja'])->json('data.id');
        $this->ci($token, [$this->fixture('opengrep.sarif')], ['project' => 'OTRO'])->assertForbidden();
        $this->ci($token, [$this->fixture('opengrep.sarif')], ['asset' => (string) $other])->assertStatus(422);
        $this->ci('tfc_inventado', [$this->fixture('opengrep.sarif')])->assertUnauthorized();
        $this->ci('', [$this->fixture('opengrep.sarif')])->assertUnauthorized();

        $id = $this->asSystem(fn () => DB::table('ci_tokens')->value('id'));
        $this->actingInOrg($this->leader, $this->org)->deleteJson("/api/proyectos/PCL/seguridad/ci/tokens/{$id}")->assertOk();
        $this->ci($token, [$this->fixture('opengrep.sarif')])->assertUnauthorized();

        $this->asSystem(fn () => DB::table('ci_tokens')->update(['revoked_at' => null, 'expires_at' => now()->subDay()]));
        $this->ci($token, [$this->fixture('opengrep.sarif')])->assertUnauthorized();
    }

    public function test_bad_files_are_rejected_without_breaking_anything(): void
    {
        $files = array_map(fn ($i) => UploadedFile::fake()->createWithContent("r{$i}.sarif", '{}'), range(1, 11));
        $this->sendFromCi($files)->assertStatus(422);

        $this->sendFromCi([UploadedFile::fake()->createWithContent('../../../../etc/cron.d/x.json', 'esto no es json')])->assertStatus(202);
        $job = $this->asSystem(fn () => ScanJob::latest('id')->first());
        $this->assertSame('fallo', $job->status);
        $this->assertStringContainsString('no es un JSON válido', $job->error);
        $artifact = $this->asSystem(fn () => ScanArtifact::latest('id')->first());
        $this->assertSame('x.json', $artifact->original_name);
        $this->assertStringStartsWith("sec/{$this->org->id}/trabajos/", $artifact->path);
        $this->assertStringNotContainsString('..', $artifact->path);
    }

    public function test_zap_results_from_a_manual_upload(): void
    {
        $url = $this->postJson('/api/proyectos/PCL/seguridad/activos', ['kind' => 'url', 'ref' => 'https://qa.pagos-pcl.pe', 'criticality' => 'media'])->json('data.id');
        $this->upload([$this->fixture('zap.json')], $url)->assertStatus(202);

        $xss = $this->asSystem(fn () => Finding::where('rule_id', '40012')->first());
        $this->assertSame('dast', $xss->category);
        $this->assertSame('GET https://qa.pagos-pcl.pe/buscar · q', $xss->location); // sin la parte «?…»
        $this->assertSame('CWE-79', $xss->cwe);
        $this->getJson('/api/proyectos/PCL/seguridad')->assertOk()->assertJsonPath('data.open.alta', 1)->assertJsonPath('data.open.media', 1);
    }

    public function test_opengrep_rule_names_from_temporary_folders_keep_the_same_fingerprint(): void
    {
        // Así llegan los nombres reales de Opengrep: con la carpeta temporal del trabajo delante.
        $sarif = fn (string $folder) => ['version' => '2.1.0', 'runs' => [['tool' => ['driver' => ['name' => 'Opengrep', 'rules' => [['id' => "{$folder}.tfa.php.sqli.concat", 'shortDescription' => ['text' => "Opengrep Finding: {$folder}.tfa.php.sqli.concat"]]]]], 'results' => [['ruleId' => "{$folder}.tfa.php.sqli.concat", 'message' => ['text' => 'La consulta SQL se arma pegando datos del usuario.'], 'locations' => [['physicalLocation' => ['artifactLocation' => ['uri' => 'app/a.php'], 'region' => ['startLine' => 4]]]]]]]]];
        $a = ResultParser::parse('sarif', $sarif('tmp.tfa-3-abc123'))['findings'][0];
        $b = ResultParser::parse('sarif', $sarif('tmp.tfa-9-zz99'))['findings'][0];

        $this->assertSame('tfa.php.sqli.concat', $a['rule_id']);
        $this->assertSame($a['fingerprint'], $b['fingerprint']);
        $this->assertSame('La consulta SQL se arma pegando datos del usuario.', $a['title']); // no «Opengrep Finding: …»
    }

    public function test_original_files_are_deleted_after_180_days_but_findings_stay(): void
    {
        $this->sendFromCi([$this->fixture('opengrep.sarif')])->assertStatus(202);
        $artifact = $this->asSystem(fn () => ScanArtifact::first());
        $this->assertTrue(Storage::disk('local')->exists($artifact->path));
        $this->asSystem(fn () => ScanArtifact::whereKey($artifact->id)->update(['created_at' => now()->subDays(181)]));

        $this->artisan('tfa:scan-schedule')->assertSuccessful();

        $this->assertFalse(Storage::disk('local')->exists($artifact->path));
        $this->assertSame(0, $this->asSystem(fn () => ScanArtifact::count()));
        $this->assertSame(2, $this->asSystem(fn () => Finding::count()));
    }

    // ---------- EPSS y KEV ----------

    public function test_epss_and_kev_raise_the_priority_and_only_the_superadmin_loads_them(): void
    {
        $this->sendFromCi([$this->fixture('trivy.json')])->assertStatus(202);
        $lodash = fn () => $this->asSystem(fn () => Finding::where('cve', 'CVE-2021-23337')->first());
        $php = fn () => $this->asSystem(fn () => Finding::where('cve', 'CVE-2024-4577')->first());
        $this->assertSame('alta', $lodash()->priority); // media + activo alta

        $file = fn ($n) => UploadedFile::fake()->createWithContent($n, file_get_contents($this->fixturePath($n)));
        $this->actingInOrg($this->leader, $this->org)->post('/api/plataforma/integraciones/epss/archivo', ['file' => $file('epss.csv')], ['Accept' => 'application/json'])->assertForbidden();

        $super = $this->superadmin();
        $this->actingAs($super)->post('/api/plataforma/integraciones/epss/archivo', ['file' => $file('epss.csv')], ['Accept' => 'application/json'])->assertOk();
        $this->post('/api/plataforma/integraciones/kev/archivo', ['file' => $file('kev.json')], ['Accept' => 'application/json'])->assertOk();
        $this->post('/api/plataforma/integraciones/kev/archivo', ['file' => $file('epss.csv')], ['Accept' => 'application/json'])->assertStatus(422);

        $this->assertSame('critica', $lodash()->priority); // media + EPSS 34 % + activo alta
        $this->assertStringContainsString('EPSS 34 %', $lodash()->priority_reason);
        $this->assertSame('critica', $php()->priority);
        $this->assertStringContainsString('KEV', $php()->priority_reason);
    }

    // ---------- Runners ----------

    public function test_runners_take_only_their_jobs_and_send_results(): void
    {
        $super = $this->superadmin();
        $code = $this->actingAs($super)->postJson('/api/plataforma/runners', ['name' => 'runner-codigo-1', 'kind' => 'codigo'])->assertCreated()->json('data.token');
        $dast = $this->postJson('/api/plataforma/runners', ['name' => 'runner-dast', 'kind' => 'dast'])->assertCreated()->json('data.token');

        // Un runner de otra organización no ve los trabajos de GSC.
        $other = $this->makeOrg('andina');
        $otherAdmin = $this->withMfa($this->makeMember($other, 'admin'));
        $foreign = $this->actingInOrg($otherAdmin, $other)->postJson('/api/org/runners', ['name' => 'runner-andina', 'kind' => 'codigo'])->assertCreated()->json('data.token');
        $userInGsc = $this->makeMember($this->org, 'usuario');
        $this->actingInOrg($userInGsc, $this->org)->postJson('/api/org/runners', ['name' => 'intruso', 'kind' => 'codigo'])->assertForbidden();

        $this->actingInOrg($this->leader, $this->org)->postJson('/api/proyectos/PCL/seguridad/escaneos', ['asset_id' => $this->assetId()])->assertCreated();
        $this->runner($foreign)->postJson('/api/runner/trabajo')->assertNoContent();
        $this->runner($dast)->postJson('/api/runner/trabajo')->assertNoContent(); // un repositorio no es para el runner DAST
        $job = $this->runner($code)->postJson('/api/runner/trabajo')->assertOk()->json('data');
        $this->assertSame('git', $job['source']['type']);
        $this->assertSame('https://github.com/pcl/portal-pagos.git', $job['source']['url']);
        $this->assertNull($job['source']['token']); // el proyecto no conectó GitHub: se clona sin token

        // Otro runner no puede tocar ese trabajo.
        $this->runner($dast)->post("/api/runner/trabajos/{$job['id']}/resultados", ['status' => 'ok'], ['Accept' => 'application/json'])->assertNotFound();
        $this->runner($code)->postJson("/api/runner/trabajos/{$job['id']}/registro", ['lines' => ['semgrep: listo']])->assertOk();
        $this->runner($code)->post("/api/runner/trabajos/{$job['id']}/resultados", ['status' => 'ok', 'commit' => '8f3c2a1', 'files' => [$this->fixture('opengrep.sarif'), $this->fixture('gitleaks.sarif')]], ['Accept' => 'application/json'])->assertStatus(202);

        $done = $this->asSystem(fn () => ScanJob::find($job['id']));
        $this->assertSame('terminado', $done->status);
        $this->assertSame(3, $done->summary['nuevos']);
        $this->assertStringContainsString('semgrep: listo', $done->log);

        // Revocado: su token ya no sirve.
        $id = $this->asSystem(fn () => DB::table('scan_runners')->where('name', 'runner-codigo-1')->value('id'));
        $this->actingAs($super)->deleteJson("/api/plataforma/runners/{$id}")->assertOk();
        $this->runner($code)->postJson('/api/runner/trabajo')->assertUnauthorized();
    }

    public function test_an_expired_letter_stops_a_queued_web_scan(): void
    {
        $url = $this->postJson('/api/proyectos/PCL/seguridad/activos', ['kind' => 'url', 'ref' => 'https://qa.pagos-pcl.pe', 'criticality' => 'alta'])->json('data.id');
        $this->post("/api/proyectos/PCL/seguridad/activos/{$url}/carta", ['file' => UploadedFile::fake()->createWithContent('c.pdf', '%PDF-1.4 x'), 'expires_on' => now()->addDay()->toDateString()], ['Accept' => 'application/json'])->assertOk();
        $this->verifyDomain('PCL', $url);
        $this->postJson('/api/proyectos/PCL/seguridad/escaneos', ['asset_id' => $url])->assertCreated();
        $this->asSystem(fn () => SecAsset::whereKey($url)->update(['auth_expires_on' => now()->subDay()->toDateString()]));

        $super = $this->superadmin();
        $dast = $this->actingAs($super)->postJson('/api/plataforma/runners', ['name' => 'runner-dast', 'kind' => 'dast'])->json('data.token');
        $this->runner($dast)->postJson('/api/runner/trabajo')->assertNoContent();
        $this->assertSame('La carta de autorización venció.', $this->asSystem(fn () => ScanJob::latest('id')->value('error')));
    }

    public function test_a_zip_is_downloaded_only_by_the_runner_that_took_the_job(): void
    {
        $zip = $this->postJson('/api/proyectos/PCL/seguridad/activos', ['kind' => 'zip', 'ref' => 'entrega-v2.4.zip', 'criticality' => 'media'])->json('data.id');
        $this->post("/api/proyectos/PCL/seguridad/activos/{$zip}/archivo", ['file' => UploadedFile::fake()->createWithContent('x.zip', 'no soy zip')], ['Accept' => 'application/json'])->assertStatus(422);
        $this->post("/api/proyectos/PCL/seguridad/activos/{$zip}/archivo", ['file' => UploadedFile::fake()->createWithContent('x.zip', "PK\x03\x04contenido")], ['Accept' => 'application/json'])->assertOk();
        $this->postJson('/api/proyectos/PCL/seguridad/escaneos', ['asset_id' => $zip])->assertCreated();

        $super = $this->superadmin();
        $a = $this->actingAs($super)->postJson('/api/plataforma/runners', ['name' => 'r1', 'kind' => 'codigo'])->json('data.token');
        $b = $this->postJson('/api/plataforma/runners', ['name' => 'r2', 'kind' => 'codigo'])->json('data.token');
        $job = $this->runner($a)->postJson('/api/runner/trabajo')->assertOk()->json('data');
        $this->assertSame('zip', $job['source']['type']);

        $this->runner($b)->get("/api/runner/trabajos/{$job['id']}/archivo")->assertNotFound();
        $this->runner($a)->get("/api/runner/trabajos/{$job['id']}/archivo")->assertOk();
    }

    // ---------- Ayudantes ----------

    /** Envía como el CI con un token nuevo del proyecto PCL. */
    private function sendFromCi(array $files, array $extra = [])
    {
        $plain = 'tfc_'.bin2hex(random_bytes(20));
        $this->asSystem(fn () => CiToken::forceCreate(['org_id' => $this->org->id, 'project_id' => Project::where('org_id', $this->org->id)->where('key', 'PCL')->value('id'), 'name' => 'CI', 'prefix' => substr($plain, 0, 8), 'token_hash' => hash('sha256', $plain), 'expires_at' => now()->addYear()]));

        return $this->ci($plain, $files, $extra);
    }

    /** Pedido sin sesión, como lo haría el CI (después se restablecen las cabeceras de la prueba). */
    private function ci(string $token, array $files, array $extra = [])
    {
        $saved = $this->defaultHeaders;
        $this->flushSession();
        app('auth')->forgetGuards();
        $response = $this->withHeaders(['Authorization' => "Bearer {$token}", 'Accept' => 'application/json', 'Origin' => '', 'Referer' => ''])->post('/api/v1/escaneos', $extra + ['files' => $files]);
        $this->defaultHeaders = $saved;

        return $response;
    }

    /** Al volver a actuar como persona, se quitan las cabeceras del CI o del runner. */
    public function actingAs($user, $guard = null)
    {
        unset($this->defaultHeaders['Authorization']);
        $this->withHeader('Origin', 'http://localhost:5173')->withHeader('Referer', 'http://localhost:5173/');

        return parent::actingAs($user, $guard);
    }

    private function runner(string $token): static
    {
        $this->flushSession();
        app('auth')->forgetGuards();

        return $this->withHeaders(['Authorization' => "Bearer {$token}", 'Accept' => 'application/json', 'Origin' => '', 'Referer' => '']);
    }

    private function upload(array $files, int $assetId)
    {
        return $this->post('/api/proyectos/PCL/seguridad/escaneos/subir', ['asset_id' => $assetId, 'files' => $files], ['Accept' => 'application/json']);
    }

    private function superadmin(): User
    {
        return $this->withMfa(User::factory()->create(['is_platform_admin' => true]));
    }

    /** El superadministrador y los administradores deben tener el segundo factor (S1). */
    private function withMfa(User $user): User
    {
        $mfa = app(MfaService::class);
        $mfa->enable($user, Totp::code($mfa->start($user), intdiv(time(), 30)));

        return $user->fresh();
    }

    private function fixturePath(string $name): string
    {
        return base_path("tests/fixtures/security/{$name}");
    }

    private function fixture(string $name): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, file_get_contents($this->fixturePath($name)));
    }

    private function assetId(): int
    {
        return $this->asSystem(fn () => SecAsset::where('kind', 'repo')->orderBy('id')->value('id'));
    }

    private function addToProject(string $roleKey): User
    {
        $user = $this->makeMember($this->org, 'usuario');
        $role = $this->asSystem(fn () => Role::where('org_id', $this->org->id)->where('scope', 'project')->where('key', $roleKey)->value('id'));
        $this->actingInOrg($this->leader, $this->org)->postJson('/api/proyectos/PCL/equipo', ['email' => $user->email, 'role_id' => $role])->assertCreated();

        return $user;
    }
}

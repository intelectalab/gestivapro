<?php

namespace Tests\Feature;

use App\Jobs\SendWebhook;
use App\Models\CiToken;
use App\Models\Finding;
use App\Models\Organization;
use App\Models\OrgSetting;
use App\Models\Project;
use App\Models\ScanJob;
use App\Models\SecAsset;
use App\Models\User;
use App\Models\Webhook;
use App\Support\Auth\MfaService;
use App\Support\Auth\Totp;
use App\Support\Delivery\DeliverySettings;
use App\Support\Integrations\Webhooks;
use App\Support\Network\PublicAddress;
use App\Support\Security\Scanning;
use App\Support\Tenancy\OrgContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * S25 · Correcciones de escaneo: los escaneos de rama y de pull request no tocan los hallazgos de la rama
 * principal (SEC-17), el CI consulta el estado con su token (SEC-19), no se escanean direcciones internas
 * (SEC-16), los webhooks firman con hora, reintentan y cambian de secreto (SEC-18) y el fragmento de los
 * hallazgos cerrados se borra al vencer la retención (SEC-20).
 */
class BranchScansAndHardeningTest extends TestCase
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
        $this->postJson('/api/proyectos/PCL/seguridad/activos', ['kind' => 'repo', 'ref' => 'https://github.com/pcl/portal-pagos', 'branch' => 'main', 'criticality' => 'alta'])->assertCreated();
    }

    public function test_a_pull_request_scan_is_compared_with_main_and_does_not_touch_its_findings(): void
    {
        $token = $this->ciToken('PCL');
        $this->ci($token, [$this->fixture('opengrep.sarif'), $this->fixture('trivy.json')], ['commit' => 'a1f9c2e', 'branch' => 'main'])->assertStatus(202)->assertJsonPath('data.scope', 'principal');
        $before = $this->asSystem(fn () => Finding::orderBy('id')->get(['id', 'status', 'last_seen_job_id'])->toArray());
        $this->assertCount(5, $before);

        // El PR ya no trae el MD5 (lo corrigió) y agrega un hallazgo nuevo: en main no cambia nada.
        $sarif = json_decode(file_get_contents($this->fixturePath('opengrep.sarif')), true);
        $extra = $sarif['runs'][0]['results'][0];
        unset($sarif['runs'][0]['results'][1]);
        $extra['ruleId'] = 'php.lang.security.eval-use';
        $extra['message']['text'] = 'Uso de eval con datos del usuario';
        $extra['locations'][0]['physicalLocation']['artifactLocation']['uri'] = 'app/Nuevo/Evaluar.php';
        $sarif['runs'][0]['results'][] = $extra;
        $response = $this->ci($token, [UploadedFile::fake()->createWithContent('opengrep.sarif', json_encode($sarif))], ['commit' => str_repeat('b', 40), 'branch' => 'main', 'pr' => 42, 'source_branch' => 'feature/pagos'])
            ->assertStatus(202)->assertJsonPath('data.scope', 'rama');

        $this->assertSame($before, $this->asSystem(fn () => Finding::orderBy('id')->get(['id', 'status', 'last_seen_job_id'])->toArray()));
        $job = $this->asSystem(fn () => ScanJob::find($response->json('data.scan')));
        $this->assertSame(['rama', 42, 'feature/pagos'], [$job->scope, $job->pr_number, $job->source_branch]);
        $this->assertSame(['nuevos' => 1, 'repetidos' => 1, 'ya_no_aparecen' => 1], array_intersect_key($job->summary, array_flip(['nuevos', 'repetidos', 'ya_no_aparecen'])));
        $this->assertSame('app/Nuevo/Evaluar.php', $job->branch_diff['new'][0]['file']);
        $this->assertStringContainsString('MD5', mb_strtoupper($job->branch_diff['gone'][0]['title']));

        // La pantalla ve la comparación; el CI consulta el estado con su token.
        $this->actingInOrg($this->leader, $this->org)->getJson("/api/proyectos/PCL/seguridad/escaneos/{$job->id}")->assertOk()
            ->assertJsonPath('data.scope', 'rama')->assertJsonPath('data.pr', 42)->assertJsonPath('data.diff.new_count', 1);
        $this->ciGet($token, "/api/v1/escaneos/{$job->id}")->assertOk()
            ->assertJsonPath('data.done', true)->assertJsonPath('data.scope', 'rama')->assertJsonPath('data.new', 1)->assertJsonPath('data.gone', 1);

        // Un push a otra rama (sin PR) también es de rama; uno a main, sí cierra.
        $this->ci($token, [UploadedFile::fake()->createWithContent('opengrep.sarif', json_encode($sarif))], ['branch' => 'feature/pagos'])->assertJsonPath('data.scope', 'rama');
        $this->assertSame(0, $this->asSystem(fn () => Finding::where('status', 'cerrado')->count()));
        $this->ci($token, [UploadedFile::fake()->createWithContent('opengrep.sarif', json_encode($sarif))], ['branch' => 'main'])->assertJsonPath('data.scope', 'principal');
        $this->assertSame(1, $this->asSystem(fn () => Finding::where('status', 'cerrado')->count()));
        $this->assertSame(6, $this->asSystem(fn () => Finding::count()));
    }

    public function test_the_ci_status_only_answers_for_its_own_project(): void
    {
        $token = $this->ciToken('PCL');
        $scan = $this->ci($token, [$this->fixture('opengrep.sarif')], ['branch' => 'main'])->json('data.scan');
        $this->actingInOrg($this->leader, $this->org)->postJson('/api/proyectos', ['name' => 'Otro', 'key' => 'OTR', 'template' => 'scrum', 'lifecycle' => 'agil', 'visibility' => 'privado'])->assertCreated();
        $other = $this->ciToken('OTR');

        $this->ciGet($other, "/api/v1/escaneos/{$scan}")->assertNotFound();
        $this->ciGet('tfc_'.str_repeat('0', 40), "/api/v1/escaneos/{$scan}")->assertUnauthorized();
        $this->ciGet($token, "/api/v1/escaneos/{$scan}")->assertOk()->assertJsonPath('data.scope', 'principal');
    }

    public function test_internal_addresses_are_never_scanned(): void
    {
        foreach (['http://localhost:8080', 'http://10.0.0.5', 'http://169.254.169.254/latest/meta-data', 'https://100.64.1.1', 'https://app.interno', 'http://[::ffff:127.0.0.1]', 'http://intranet', 'https://192.168.1.10/api'] as $ref) {
            $this->postJson('/api/proyectos/PCL/seguridad/activos', ['kind' => 'url', 'ref' => $ref, 'criticality' => 'alta'])
                ->assertStatus(422)->assertJsonPath('errors.ref.0', fn (string $m) => str_contains($m, 'interna') || str_contains($m, 'dirección'));
        }
        $id = $this->postJson('/api/proyectos/PCL/seguridad/activos', ['kind' => 'url', 'ref' => 'https://qa.pagos-pcl.pe', 'criticality' => 'alta'])->assertCreated()->json('data.id');
        $pdf = UploadedFile::fake()->createWithContent('carta.pdf', "%PDF-1.7\n% carta firmada\n");
        $this->post("/api/proyectos/PCL/seguridad/activos/{$id}/carta", ['file' => $pdf, 'expires_on' => now()->addMonth()->toDateString()], ['Accept' => 'application/json'])->assertOk();
        $this->verifyDomain('PCL', $id);
        $this->postJson('/api/proyectos/PCL/seguridad/escaneos', ['asset_id' => $id])->assertCreated();

        // El nombre pasó a apuntar a una red interna mientras esperaba: el runner no lo recibe.
        PublicAddress::resolveUsing(fn (string $host) => ['10.1.2.3']);
        $super = $this->withMfa(User::factory()->create(['is_platform_admin' => true]));
        $dast = $this->actingAs($super)->postJson('/api/plataforma/runners', ['name' => 'runner-dast', 'kind' => 'dast'])->assertCreated()->json('data.token');
        $this->runner($dast)->postJson('/api/runner/trabajo')->assertNoContent();
        $job = $this->asSystem(fn () => ScanJob::where('asset_id', $id)->first());
        $this->assertSame(['fallo', 'La dirección es interna: no se escanea.'], [$job->status, $job->error]);

        // Tampoco se puede volver a poner en cola.
        $this->actingInOrg($this->leader, $this->org)->postJson('/api/proyectos/PCL/seguridad/escaneos', ['asset_id' => $id])
            ->assertStatus(422)->assertJsonPath('errors.asset_id.0', fn (string $m) => str_contains($m, 'interna'));
    }

    public function test_webhooks_sign_with_time_retry_three_times_and_rotate_the_secret(): void
    {
        $this->asSystem(fn () => SecAsset::query()->count()); // la organización ya existe
        $id = $this->postJson('/api/proyectos/PCL/integraciones/webhooks', ['name' => 'Cliente', 'url' => 'https://hooks.ejemplo.com/tfa', 'format' => 'generico', 'events' => ['issue.moved']])->assertCreated()->json('data.id');
        $status = 503;
        Http::fake(function () use (&$status) {
            return Http::response('respuesta', $status);
        });
        Queue::fake();

        $send = fn (int $attempt) => (new SendWebhook($this->org->id, $id, 'issue.moved', 'Prueba', ['project' => 'PCL'], now()->toIso8601String(), $attempt))->handle(app(OrgContext::class), app(Webhooks::class));
        $send(1);
        Queue::assertPushed(SendWebhook::class, fn (SendWebhook $j) => $j->attempt === 2);
        $send(2);
        Queue::assertPushed(SendWebhook::class, fn (SendWebhook $j) => $j->attempt === 3);
        $send(3);
        Queue::assertPushed(SendWebhook::class, 2); // el tercer intento fallido no se repite
        $this->assertSame(503, $this->asSystem(fn () => Webhook::find($id))->last_status);

        // Cambiar el secreto: el aviso siguiente se firma con el nuevo, con «hora.cuerpo».
        $secret = $this->postJson("/api/proyectos/PCL/integraciones/webhooks/{$id}/secreto")->assertOk()->json('data.secret');
        $status = 200;
        $this->postJson("/api/proyectos/PCL/integraciones/webhooks/{$id}/probar")->assertOk();
        Http::assertSent(fn (HttpRequest $r) => $r->hasHeader('X-GestivaPro-Timestamp')
            && $r->header('X-GestivaPro-Signature')[0] === 'sha256='.hash_hmac('sha256', $r->header('X-GestivaPro-Timestamp')[0].'.'.$r->body(), $secret)
            && $r->header('X-TaskFlow-Signature')[0] === 'sha256='.hash_hmac('sha256', $r->body(), $secret));

        // Otra persona del proyecto sin permiso de administrar no lo cambia.
        $dev = $this->makeMember($this->org, 'usuario');
        $this->actingInOrg($dev, $this->org)->postJson("/api/proyectos/PCL/integraciones/webhooks/{$id}/secreto")->assertNotFound();
    }

    public function test_closed_findings_lose_their_snippet_after_the_retention(): void
    {
        $this->ci($this->ciToken('PCL'), [$this->fixture('opengrep.sarif')], ['branch' => 'main'])->assertStatus(202);
        [$old, $recent, $open] = $this->asSystem(fn () => Finding::orderBy('id')->get()->take(2)->all() + [2 => null]);
        $this->asSystem(function () use ($old, $recent): void {
            Finding::whereKey($old->id)->update(['status' => 'cerrado', 'snippet' => 'md5($clave)', 'updated_at' => now()->subDays(400)]);
            Finding::whereKey($recent->id)->update(['status' => 'falso_positivo', 'snippet' => 'reciente', 'updated_at' => now()->subDays(100)]);
        });

        app(Scanning::class)->purgeSnippets();
        $this->assertNull($this->asSystem(fn () => $old->fresh())->snippet);
        $this->assertNotNull($this->asSystem(fn () => $old->fresh())->snippet_purged_at);
        $this->assertSame('reciente', $this->asSystem(fn () => $recent->fresh())->snippet);
        $this->actingInOrg($this->leader, $this->org)->getJson("/api/proyectos/PCL/seguridad/hallazgos/{$old->id}")->assertOk()->assertJsonPath('data.snippet', null)
            ->assertJsonPath('data.snippet_purged_at', fn ($v) => $v !== null);

        // La organización puede acortar el plazo (mínimo 90 días).
        app(OrgContext::class)->runForOrg($this->org->id, fn () => OrgSetting::updateOrCreate(['key' => 'delivery'], ['value' => ['snippet_days' => 90] + DeliverySettings::forOrg($this->org->id)]));
        DeliverySettings::forget();
        app(Scanning::class)->purgeSnippets();
        $this->assertNull($this->asSystem(fn () => $recent->fresh())->snippet);
        unset($open);
    }

    // ---------- Ayudas ----------

    private function ciToken(string $key): string
    {
        $plain = 'tfc_'.bin2hex(random_bytes(20));
        $this->asSystem(fn () => CiToken::forceCreate(['org_id' => $this->org->id, 'project_id' => Project::where('org_id', $this->org->id)->where('key', $key)->value('id'), 'name' => 'CI', 'prefix' => substr($plain, 0, 8), 'token_hash' => hash('sha256', $plain), 'expires_at' => now()->addYear()]));

        return $plain;
    }

    private function ci(string $token, array $files, array $extra = [])
    {
        $saved = $this->defaultHeaders;
        $this->flushSession();
        app('auth')->forgetGuards();
        $response = $this->withHeaders(['Authorization' => "Bearer {$token}", 'Accept' => 'application/json', 'Origin' => '', 'Referer' => ''])->post('/api/v1/escaneos', $extra + ['files' => $files]);
        $this->defaultHeaders = $saved;

        return $response;
    }

    private function ciGet(string $token, string $url)
    {
        $saved = $this->defaultHeaders;
        $this->flushSession();
        app('auth')->forgetGuards();
        $response = $this->withHeaders(['Authorization' => "Bearer {$token}", 'Origin' => '', 'Referer' => ''])->getJson($url);
        $this->defaultHeaders = $saved;

        return $response;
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

    private function fixturePath(string $name): string
    {
        return base_path("tests/fixtures/security/{$name}");
    }

    private function fixture(string $name): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, file_get_contents($this->fixturePath($name)));
    }
}

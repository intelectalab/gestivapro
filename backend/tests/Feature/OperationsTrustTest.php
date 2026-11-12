<?php

namespace Tests\Feature;

use App\Console\Commands\KeyRotate;
use App\Jobs\SendWebhook;
use App\Models\AuditLog;
use App\Models\Finding;
use App\Models\IssueType;
use App\Models\Notice;
use App\Models\Organization;
use App\Models\SecAsset;
use App\Models\User;
use App\Models\Webhook;
use App\Support\Audit\AuditChain;
use App\Support\Audit\AuditLogger;
use App\Support\Auth\MfaService;
use App\Support\Auth\Totp;
use App\Support\Integrations\Webhooks;
use App\Support\Ops\KeyRotation;
use App\Support\Security\DomainVerifier;
use App\Support\Tenancy\OrgContext;
use Illuminate\Encryption\Encrypter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * S26 · Operación y confianza: bitácora encadenada (TEC-10), rotar la clave sin romper firmas ni datos
 * (TEC-09), límites y paginación (TEC-11), versión oculta sin sesión (REL-01), verificación del dominio
 * antes de ZAP (SEC-16) y aislamiento en las salidas (QA-02).
 */
class OperationsTrustTest extends TestCase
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

    // ---------- TEC-10 · Bitácora encadenada ----------

    public function test_the_audit_log_is_a_chain_and_a_forged_row_breaks_it(): void
    {
        $admin = $this->withMfa($this->makeMember($this->org, 'admin'));
        $this->actingInOrg($admin, $this->org)->postJson('/api/org/bitacora/verificar')->assertOk()->assertJsonPath('data.ok', true);
        $rows = $this->asSystem(fn () => AuditLog::where('org_id', $this->org->id)->orderBy('seq')->get());
        $this->assertGreaterThan(0, $rows->count());
        $this->assertSame(AuditChain::GENESIS, $rows->first()->prev_hash);
        $this->assertSame(range(1, $rows->count()), $rows->pluck('seq')->all());
        foreach ($rows->skip(1)->values() as $i => $row) {
            $this->assertSame($rows[$i]->hash, $row->prev_hash);
        }

        // Alguien con acceso a la base agrega una fila «a mano» (no puede cambiar ni borrar: la base lo impide).
        $last = $rows->last();
        app(OrgContext::class)->runAsSystem(fn () => DB::table('audit_logs')->insert(['org_id' => $this->org->id, 'action' => 'falso', 'summary' => 'Fila inventada', 'chain_key' => $last->chain_key, 'seq' => $last->seq + 1, 'prev_hash' => $last->hash, 'hash' => str_repeat('a', 64), 'created_at' => now()]));
        $this->postJson('/api/org/bitacora/verificar')->assertStatus(409)->assertJsonPath('data.reason', 'El contenido del registro cambió');

        // La plataforma revisa todas las cadenas y deja el resultado.
        $super = $this->withMfa(User::factory()->create(['is_platform_admin' => true]));
        $this->actingAs($super)->postJson('/api/plataforma/bitacora/verificar')->assertStatus(409)->assertJsonPath('data.broken.0.chain', "org:{$this->org->id}");

        // Un usuario sin permiso de bitácora no la revisa; otra organización solo ve su cadena.
        $this->actingInOrg($this->leader, $this->org)->postJson('/api/org/bitacora/verificar')->assertForbidden();
        $other = $this->makeOrg('andina');
        $otherAdmin = $this->withMfa($this->makeMember($other, 'admin'));
        $this->actingInOrg($otherAdmin, $other)->postJson('/api/org/bitacora/verificar')->assertOk()->assertJsonPath('data.chain', "org:{$other->id}");
    }

    // ---------- TEC-09 · Rotar la clave ----------

    public function test_rotating_the_key_keeps_signatures_and_reencrypts_the_data(): void
    {
        $oldKey = (string) config('app.key');
        config(['app.signing_key' => $oldKey]);
        $hook = $this->asSystem(fn () => Webhook::forceCreate(['org_id' => $this->org->id, 'project_id' => DB::table('projects')->value('id'), 'name' => 'Cliente', 'url' => 'https://hooks.ejemplo.com/a', 'format' => 'generico', 'events' => ['issue.moved'], 'secret_encrypted' => 'secreto-original', 'active' => true]));
        $codeHashBefore = hash_hmac('sha256', 'ABCD-1234', (string) config('app.signing_key'));

        // Clave nueva; la vieja queda en las anteriores.
        $newKey = 'base64:'.base64_encode(Encrypter::generateKey('AES-256-CBC'));
        config(['app.key' => $newKey, 'app.previous_keys' => [$oldKey]]);
        app()->forgetInstance('encrypter');
        Crypt::clearResolvedInstance('encrypter');

        $rotation = app(KeyRotation::class);
        $this->assertTrue(KeyRotation::signingKeyIsSeparate());
        $this->assertSame(1, $rotation->status()['previous']);
        $this->assertSame('secreto-original', $this->asSystem(fn () => Webhook::find($hook->id))->secret_encrypted); // se lee con la anterior
        $this->assertSame(1, $rotation->reencrypt());
        $this->assertSame(['current' => 1, 'previous' => 0, 'unreadable' => 0], $rotation->status());

        // Ya no hace falta la clave vieja para leerlo; las firmas no cambiaron.
        config(['app.previous_keys' => []]);
        app()->forgetInstance('encrypter');
        Crypt::clearResolvedInstance('encrypter');
        $this->assertSame('secreto-original', $this->asSystem(fn () => Webhook::find($hook->id))->secret_encrypted);
        $this->assertSame($codeHashBefore, hash_hmac('sha256', 'ABCD-1234', (string) config('app.signing_key')));

        // El cambio del .env reemplaza o agrega la línea, sin tocar las demás.
        $env = "APP_NAME=GestivaPro\nAPP_KEY=base64:viejo\n";
        $this->assertSame("APP_NAME=GestivaPro\nAPP_KEY=base64:\$nuevo\\x\nSIGNING_KEY=k\n", KeyRotate::set(KeyRotate::set($env, 'APP_KEY', 'base64:$nuevo\\x'), 'SIGNING_KEY', 'k'));
    }

    // ---------- TEC-11 y REL-01 ----------

    public function test_page_size_limits_and_the_version_is_hidden_without_a_session(): void
    {
        $this->getJson('/api/proyectos/PCL/seguridad/hallazgos?all=1')->assertOk()->assertJsonPath('data.per_page', 200);
        $this->getJson('/api/estado')->assertOk()->assertJsonPath('data.version', config('app.version'));

        $this->flushSession();
        app('auth')->forgetGuards();
        $saved = $this->defaultHeaders;
        $this->defaultHeaders = [];
        $this->getJson('/api/estado')->assertOk()->assertJsonPath('data.ok', true)->assertJsonMissingPath('data.version');
        $this->defaultHeaders = $saved;

        // Las rutas de las pantallas, el CI y los runners tienen su propio límite.
        $routes = collect(app('router')->getRoutes()->getRoutes());
        $this->assertContains('throttle:usuario', $routes->first(fn ($r) => $r->getName() === 'api.issues.index' || $r->uri() === 'api/proyectos')?->gatherMiddleware() ?? []);
        $this->assertContains('throttle:ci', $routes->first(fn ($r) => $r->getName() === 'api.ci.scans')->gatherMiddleware());
    }

    // ---------- SEC-16 · Dominio verificado antes de ZAP ----------

    public function test_the_domain_is_verified_by_dns_or_file_and_rechecked_every_30_days(): void
    {
        $id = $this->postJson('/api/proyectos/PCL/seguridad/activos', ['kind' => 'url', 'ref' => 'https://qa.pagos-pcl.pe', 'criticality' => 'alta'])->assertCreated()->json('data.id');
        $domain = $this->getJson('/api/proyectos/PCL/seguridad/activos')->json('data.assets.0.domain');
        $this->assertStringStartsWith('gestivapro-verificacion=', $domain['token']);
        $this->assertSame('https://qa.pagos-pcl.pe/.well-known/gestivapro-verificacion.txt', $domain['file']);
        $this->assertFalse($domain['allows_scan']);

        // Sin el código en ningún lado, falla.
        $file = ['body' => 'no', 'status' => 404];
        Http::fake(function ($request) use (&$file) {
            return str_ends_with($request->url(), DomainVerifier::WELL_KNOWN) ? Http::response($file['body'], $file['status']) : Http::response('', 404);
        });
        $this->postJson("/api/proyectos/PCL/seguridad/activos/{$id}/dominio")->assertStatus(422);

        // Con el archivo en /.well-known/, se verifica.
        $file = ['body' => $domain['token']."\n", 'status' => 200];
        $this->postJson("/api/proyectos/PCL/seguridad/activos/{$id}/dominio")->assertOk()->assertJsonPath('data.method', 'archivo');
        $this->assertTrue(DomainVerifier::allowsScan($this->asSystem(fn () => SecAsset::find($id))));

        // A los 30 días se revisa otra vez; si el código ya no está, ZAP se bloquea y se avisa al líder.
        $this->travel(31)->days();
        $file = ['body' => '', 'status' => 404];
        $this->artisan('tfa:domain-check')->assertSuccessful();
        $asset = $this->asSystem(fn () => SecAsset::find($id));
        $this->assertNull($asset->domain_verified_at);
        $this->assertNotNull(DomainVerifier::problem($asset));
        $this->assertTrue($this->asSystem(fn () => Notice::where('user_id', $this->leader->id)->where('kind', 'domain_check')->exists()));

        // Verificar el dominio raíz no cubre un subdominio (cada nombre por separado).
        DomainVerifier::resolveTxtUsing(fn (string $host) => $host === 'pagos-pcl.pe' ? [$asset->domain_token] : []);
        $this->actingInOrg($this->leader, $this->org)->postJson("/api/proyectos/PCL/seguridad/activos/{$id}/dominio")->assertStatus(422);
        DomainVerifier::resolveTxtUsing(fn (string $host) => $host === 'qa.pagos-pcl.pe' ? ['"'.$asset->domain_token.'"'] : []);
        $this->postJson("/api/proyectos/PCL/seguridad/activos/{$id}/dominio")->assertOk()->assertJsonPath('data.method', 'dns');

        // Un desarrollador no la verifica.
        $dev = $this->makeMember($this->org, 'usuario');
        $this->actingInOrg($dev, $this->org)->postJson("/api/proyectos/PCL/seguridad/activos/{$id}/dominio")->assertNotFound();
    }

    public function test_assets_that_existed_before_have_30_days_of_grace(): void
    {
        $id = $this->postJson('/api/proyectos/PCL/seguridad/activos', ['kind' => 'url', 'ref' => 'https://qa.pagos-pcl.pe', 'criticality' => 'alta'])->json('data.id');
        $this->asSystem(fn () => SecAsset::whereKey($id)->update(['domain_grace_until' => now()->addDays(30)->toDateString()]));
        $this->assertTrue(DomainVerifier::allowsScan($this->asSystem(fn () => SecAsset::find($id))));
        $this->travel(31)->days();
        $this->assertFalse(DomainVerifier::allowsScan($this->asSystem(fn () => SecAsset::find($id))));
    }

    // ---------- QA-02 · Aislamiento en las salidas ----------

    public function test_no_output_leaks_data_of_another_organization(): void
    {
        $type = $this->asSystem(fn () => IssueType::where('org_id', $this->org->id)->where('key', 'tarea')->value('id'));
        $this->postJson('/api/proyectos/PCL/incidencias', ['type_id' => $type, 'title' => 'Contrato secreto GSC'])->assertCreated();
        $hook = $this->postJson('/api/proyectos/PCL/integraciones/webhooks', ['name' => 'Cliente', 'url' => 'https://hooks.ejemplo.com/gsc', 'format' => 'generico', 'events' => ['issue.moved']])->json('data.id');
        $this->asSystem(fn () => Notice::forceCreate(['org_id' => $this->org->id, 'user_id' => $this->leader->id, 'kind' => 'mention', 'title' => 'Aviso privado de GSC']));
        $asset = $this->asSystem(fn () => SecAsset::forceCreate(['org_id' => $this->org->id, 'project_id' => DB::table('projects')->value('id'), 'kind' => 'repo', 'name' => 'repo', 'ref' => 'https://github.com/gsc/repo', 'criticality' => 'alta']));
        $finding = $this->asSystem(fn () => Finding::forceCreate(['org_id' => $this->org->id, 'project_id' => $asset->project_id, 'asset_id' => $asset->id, 'fingerprint' => str_repeat('f', 64), 'title' => 'Inyección SQL', 'category' => 'sast', 'engine' => 'opengrep', 'last_seen_at' => now(), 'severity' => 'alta', 'priority' => 'alta', 'status' => 'nuevo', 'first_seen_at' => now()]));

        $other = $this->makeOrg('andina');
        $outsider = $this->makeMember($other, 'lider_proyectos');
        $this->actingInOrg($outsider, $other);

        // Búsqueda, avisos, ficha de un hallazgo, exportación del SBOM y bitácora: nada de GSC.
        $this->assertStringNotContainsString('Contrato secreto', $this->getJson('/api/buscar?q=Contrato')->assertOk()->getContent());
        $this->assertStringNotContainsString('Aviso privado', $this->getJson('/api/avisos')->assertOk()->getContent());
        $this->getJson("/api/proyectos/PCL/seguridad/hallazgos/{$finding->id}")->assertNotFound();
        $this->getJson("/api/proyectos/PCL/componentes/{$asset->id}/exportar/cyclonedx")->assertNotFound();

        // La cola: un trabajo con el webhook de GSC pero la organización de Andina no envía nada.
        Http::fake();
        (new SendWebhook($other->id, $hook, 'issue.moved', 'x', [], now()->toIso8601String()))->handle(app(OrgContext::class), app(Webhooks::class));
        Http::assertNothingSent();

        // Solo los catálogos y lo de la plataforma pueden no tener organización: una tabla nueva que la deje
        // opcional por error se detecta aquí (y las demás, por ser obligatoria, nunca quedan sin organización).
        $nullable = collect(DB::select("select table_name from information_schema.columns where table_schema = current_schema() and column_name = 'org_id' and is_nullable = 'YES'"))->pluck('table_name')->sort()->values()->all();
        $this->assertSame(['audit_controls', 'audit_logs', 'audit_standards', 'platform_incidents', 'scan_runners', 'signups'], $nullable);
        app(AuditLogger::class); // el registrador sigue disponible tras las pruebas
    }

    private function withMfa(User $user): User
    {
        $mfa = app(MfaService::class);
        $mfa->enable($user, Totp::code($mfa->start($user), intdiv(time(), 30)));

        return $user->fresh();
    }
}

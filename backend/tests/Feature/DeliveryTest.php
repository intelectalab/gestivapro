<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\CiToken;
use App\Models\Environment;
use App\Models\Finding;
use App\Models\FindingEvent;
use App\Models\Issue;
use App\Models\Notice;
use App\Models\Organization;
use App\Models\Project;
use App\Models\Role;
use App\Models\User;
use App\Models\Version;
use App\Models\WorkflowState;
use App\Support\Auth\MfaService;
use App\Support\Auth\Totp;
use App\Support\Delivery\Standard;
use App\Support\Tenancy\OrgContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * S5 · Hallazgos, Estándar mínimo, semáforo, bloqueo de Producción y avisos:
 * estados y plazos, decisiones (con su permiso), incidencia vinculada, evidencias, entrega forzada
 * (permiso aparte + 2FA), y ataques: otra organización, otro proyecto, ids ajenos y avisos de otros.
 */
class DeliveryTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    private User $leader;

    /** @var array<int, string> */
    private array $secrets = [];

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Storage::fake('local');
        $this->org = $this->makeOrg('gsc', 'GSC', 'interna');
        $this->leader = $this->withMfa($this->makeMember($this->org, 'lider_proyectos'));
        $this->actingInOrg($this->leader, $this->org)->postJson('/api/proyectos', ['name' => 'Portal', 'key' => 'PCL', 'template' => 'scrum', 'lifecycle' => 'agil', 'visibility' => 'privado'])->assertCreated();
        $this->postJson('/api/proyectos/PCL/seguridad/activos', ['kind' => 'repo', 'ref' => 'https://github.com/pcl/portal-pagos', 'criticality' => 'alta'])->assertCreated();
        $this->postJson('/api/proyectos/PCL/versiones', ['name' => '2.4', 'release_on' => today()->addDays(2)->toDateString(), 'status' => 'en_curso'])->assertCreated();
    }

    public function test_findings_get_a_due_date_history_and_a_critical_alert(): void
    {
        $this->scan(['opengrep.sarif']);
        $sql = $this->sql();
        $this->assertSame('nuevo', $sql->status);
        $this->assertSame('critica', $sql->priority);
        $this->assertSame(today()->addDays(7)->toDateString(), $sql->due_on->toDateString()); // crítica = 7 días
        $this->assertTrue($this->asSystem(fn () => FindingEvent::where('finding_id', $sql->id)->where('text', 'like', 'Primera vez visto%')->exists()));
        $this->assertSame(1, $this->asSystem(fn () => Notice::where('user_id', $this->leader->id)->where('kind', 'finding_critical')->count()));

        $list = $this->getJson('/api/proyectos/PCL/seguridad/hallazgos?priority=critica')->assertOk();
        $this->assertSame(1, $list->json('data.total'));
        $this->assertContains('S4', $list->json('data.rows.0.points')); // bloquea S4 del Estándar
        $this->getJson("/api/proyectos/PCL/seguridad/hallazgos/{$sql->id}")->assertOk()->assertJsonPath('data.explanation.name', 'Inyección SQL');
        $this->assertSame(1, $this->getJson('/api/proyectos/PCL/seguridad/hallazgos?point=S4')->json('data.total'));
    }

    public function test_the_project_header_shows_the_seal_only_to_who_can_see_security(): void
    {
        $this->scan(['opengrep.sarif']);

        $header = $this->actingInOrg($this->leader, $this->org)->getJson('/api/proyectos/PCL/cabecera')->assertOk();
        $header->assertJsonPath('data.standard.light', 'rojo')->assertJsonPath('data.standard.allows_production', false)->assertJsonPath('data.standard.version', '2.4');
        $this->assertGreaterThanOrEqual(1, $header->json('data.findings.critical'));
        $this->assertSame(21, $header->json('data.standard.total'));

        $client = $this->addToProject('cliente');
        $this->actingInOrg($client, $this->org)->getJson('/api/proyectos/PCL/cabecera')->assertOk()
            ->assertJsonPath('data.standard', null)->assertJsonPath('data.findings', null);

        $other = $this->makeOrg('andina');
        $outsider = $this->makeMember($other, 'admin');
        $this->actingInOrg($outsider, $other)->getJson('/api/proyectos/PCL/cabecera')->assertNotFound();
    }

    public function test_status_flow_only_the_scan_closes_and_fixed_findings_reopen(): void
    {
        $dev = $this->addToProject('dev');
        $this->scan(['opengrep.sarif']);
        $sql = $this->sql();

        $this->actingInOrg($this->leader, $this->org)->patchJson("/api/proyectos/PCL/seguridad/hallazgos/{$sql->id}", ['assignee_id' => $dev->id])->assertOk();
        $this->assertSame('en_correccion', $this->fresh($sql)->status);
        $this->patchJson("/api/proyectos/PCL/seguridad/hallazgos/{$sql->id}", ['status' => 'cerrado'])->assertStatus(422); // cerrar lo hace el escaneo
        $this->actingInOrg($dev, $this->org)->patchJson("/api/proyectos/PCL/seguridad/hallazgos/{$sql->id}", ['status' => 'corregido'])->assertOk();

        // El escaneo lo vuelve a ver: se reabre (estaba marcado como corregido, pero no lo estaba).
        $this->actingInOrg($this->leader, $this->org);
        $this->scan(['opengrep.sarif']);
        $this->assertSame('en_correccion', $this->fresh($sql)->status);
        $this->assertSame(1, $this->fresh($sql)->reopened_count);

        // El escaneo ya no lo ve: se cierra.
        $sarif = json_decode(file_get_contents(base_path('tests/fixtures/security/opengrep.sarif')), true);
        $sarif['runs'][0]['results'] = array_values(array_filter($sarif['runs'][0]['results'], fn ($r) => ! str_contains($r['ruleId'], 'tainted-sql')));
        $this->scanRaw([UploadedFile::fake()->createWithContent('opengrep.sarif', json_encode($sarif))]);
        $this->assertSame('cerrado', $this->fresh($sql)->status);
    }

    public function test_decisions_need_accept_permission_reason_and_at_most_365_days(): void
    {
        $dev = $this->addToProject('dev');
        $this->scan(['opengrep.sarif']);
        $sql = $this->sql();
        $url = "/api/proyectos/PCL/seguridad/hallazgos/{$sql->id}/decision";

        $this->actingInOrg($dev, $this->org)->postJson($url, ['decision' => 'falso_positivo', 'reason' => 'No es real, es código de prueba'])->assertForbidden();
        $this->actingInOrg($this->leader, $this->org)->postJson($url, ['decision' => 'riesgo_aceptado', 'reason' => ''])->assertStatus(422);
        $this->postJson($url, ['decision' => 'riesgo_aceptado', 'reason' => 'Solo en red interna hasta la 2.5', 'expires_on' => today()->addDays(400)->toDateString()])->assertStatus(422)->assertJsonPath('errors.expires_on.0', 'El riesgo se acepta por 365 días como máximo.');
        $this->postJson($url, ['decision' => 'riesgo_aceptado', 'reason' => 'Solo en red interna hasta la 2.5', 'expires_on' => today()->addDays(30)->toDateString()])->assertOk();
        $this->assertSame('riesgo_aceptado', $this->fresh($sql)->status);
        $this->assertTrue($this->asSystem(fn () => AuditLog::where('action', 'security.finding_decision')->exists()));

        // Un escaneo nuevo respeta la decisión; al vencer, el comando diario lo reabre.
        $this->scan(['opengrep.sarif']);
        $this->assertSame('riesgo_aceptado', $this->fresh($sql)->status);
        $this->asSystem(fn () => Finding::whereKey($sql->id)->update(['decision_expires_on' => today()->subDay()]));
        $this->artisan('tfa:delivery-daily')->assertSuccessful();
        $this->assertSame('nuevo', $this->fresh($sql)->status);

        // El Área de revisión también acepta riesgos (sin ser integrante del proyecto).
        $reviewer = $this->makeMember($this->org, 'revision');
        $this->actingInOrg($reviewer, $this->org)->postJson($url, ['decision' => 'falso_positivo', 'reason' => 'Revisado: es una consulta fija sin datos del usuario'])->assertOk();
    }

    public function test_issue_from_finding_and_finishing_it_marks_the_finding_fixed(): void
    {
        $this->scan(['opengrep.sarif']);
        $sql = $this->sql();
        $key = $this->postJson("/api/proyectos/PCL/seguridad/hallazgos/{$sql->id}/incidencia")->assertCreated()->json('data.key');
        $this->postJson("/api/proyectos/PCL/seguridad/hallazgos/{$sql->id}/incidencia")->assertStatus(422); // una sola
        $issueId = $this->fresh($sql)->issue_id;
        $issue = $this->asSystem(fn () => Issue::with('labels')->where('id', $issueId)->first());
        $this->assertSame($key, 'PCL-'.$issue->number);
        $this->assertSame('seguridad', $issue->labels->first()->name);

        $done = $this->asSystem(fn () => WorkflowState::where('project_id', $issue->project_id)->where('category', 'terminado')->value('id'));
        $this->patchJson("/api/proyectos/PCL/incidencias/{$issue->number}", ['status_id' => $done])->assertOk();
        $this->assertSame('corregido', $this->fresh($sql)->status);
    }

    public function test_standard_light_production_block_and_forced_delivery(): void
    {
        $this->scan(['opengrep.sarif']); // SQLi crítica abierta
        $eval = $this->asSystem(fn () => app(OrgContext::class)->runForOrg($this->org->id, fn () => app(Standard::class)->evaluate(Project::where('key', 'PCL')->first())));
        $this->assertSame('rojo', $eval['light']);
        $this->assertSame('falla', collect($eval['items'])->firstWhere('code', 'S4')['result']);
        $this->assertSame('sin_evidencia', collect($eval['items'])->firstWhere('code', 'S2')['result']); // sin ZAP en 30 días
        $this->assertSame('pendiente', collect($eval['items'])->firstWhere('code', 'S7')['result']);

        // Producción bloqueada (el Líder tiene «Desplegar a Producción», pero el semáforo está en rojo).
        $prod = $this->asSystem(fn () => Environment::where('kind', 'produccion')->value('id'));
        $this->postJson('/api/proyectos/PCL/despliegues', ['environment_id' => $prod, 'version_label' => '2.4.0', 'code' => $this->code($this->leader)])->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'No se puede pasar a Producción'));

        // Evidencia manual: solo PDF o imagen, con enlace o archivo.
        $version = $this->asSystem(fn () => Version::where('name', '2.4')->value('id'));
        $this->postJson('/api/proyectos/PCL/entrega/puntos/S7', ['version_id' => $version, 'result' => 'cumple', 'evidence' => 'Prueba con dos usuarios'])->assertStatus(422);
        $this->post('/api/proyectos/PCL/entrega/puntos/S7', ['version_id' => $version, 'result' => 'cumple', 'evidence' => 'Prueba con dos usuarios', 'file' => UploadedFile::fake()->createWithContent('x.pdf', '<?php system($_GET[1]);')], ['Accept' => 'application/json'])->assertStatus(422);
        $this->post('/api/proyectos/PCL/entrega/puntos/S7', ['version_id' => $version, 'result' => 'cumple', 'evidence' => 'Prueba con dos usuarios', 'file' => UploadedFile::fake()->createWithContent('acta.pdf', "%PDF-1.7\nacta")], ['Accept' => 'application/json'])->assertOk();
        $this->postJson('/api/proyectos/PCL/entrega/puntos/S4', ['version_id' => $version, 'result' => 'cumple', 'evidence' => 'Lo marco a mano para saltarme el escaneo'])->assertStatus(422); // automático
        $this->getJson("/api/proyectos/PCL/entrega?version_id={$version}")->assertOk()->assertJsonPath('data.light', 'rojo');

        // Forzar: el Líder no tiene «Forzar entrega»; el Área de revisión sí, con motivo y 2FA.
        $this->postJson('/api/proyectos/PCL/entrega/forzar', ['version_id' => $version, 'reason' => 'Corrección urgente del cobro duplicado en producción', 'code' => '000000'])->assertForbidden();
        $reviewer = $this->withMfa($this->makeMember($this->org, 'revision'));
        $this->actingInOrg($reviewer, $this->org)->postJson('/api/proyectos/PCL/entrega/forzar', ['version_id' => $version, 'reason' => 'Muy corto', 'code' => $this->code($reviewer)])->assertStatus(422);
        $this->postJson('/api/proyectos/PCL/entrega/forzar', ['version_id' => $version, 'reason' => 'Corrección urgente del cobro duplicado en producción', 'code' => '000000'])->assertStatus(422);
        $this->postJson('/api/proyectos/PCL/entrega/forzar', ['version_id' => $version, 'reason' => 'Corrección urgente del cobro duplicado en producción', 'code' => $this->code($reviewer)])->assertOk();
        $this->assertTrue($this->asSystem(fn () => AuditLog::where('action', 'delivery.force')->exists()));

        // Con la entrega forzada, Producción ya se puede registrar.
        $this->actingInOrg($this->leader, $this->org)->postJson('/api/proyectos/PCL/despliegues', ['environment_id' => $prod, 'version_label' => '2.4.0', 'code' => $this->code($this->leader)])->assertCreated();
        $gates = collect($this->getJson('/api/proyectos/PCL/ciclo')->json('data.phases'))->flatMap(fn ($p) => $p['gates'])->where('kind', 'security')->keyBy('check_key');
        $this->assertSame('cumple', $gates['standard_complete']['state']);
    }

    public function test_attackers_from_other_org_or_project_or_role_are_stopped(): void
    {
        $this->scan(['opengrep.sarif']);
        $sql = $this->sql();
        $client = $this->addToProject('cliente');
        $this->actingInOrg($client, $this->org)->getJson('/api/proyectos/PCL/seguridad/hallazgos')->assertForbidden();
        $this->getJson('/api/proyectos/PCL/entrega')->assertForbidden();

        // Otro proyecto de la misma organización no alcanza hallazgos de PCL por id.
        $this->actingInOrg($this->leader, $this->org)->postJson('/api/proyectos', ['name' => 'Otro', 'key' => 'OTR', 'template' => 'kanban', 'lifecycle' => 'agil', 'visibility' => 'privado'])->assertCreated();
        $this->getJson("/api/proyectos/OTR/seguridad/hallazgos/{$sql->id}")->assertNotFound();
        $this->patchJson("/api/proyectos/OTR/seguridad/hallazgos/{$sql->id}", ['status' => 'corregido'])->assertNotFound();
        $this->postJson('/api/proyectos/OTR/seguridad/hallazgos/lote', ['ids' => [$sql->id], 'action' => 'status', 'status' => 'corregido'])->assertNotFound();
        $pclVersion = $this->asSystem(fn () => Version::where('name', '2.4')->value('id'));
        $this->postJson('/api/proyectos/OTR/entrega/puntos/S7', ['version_id' => $pclVersion, 'result' => 'cumple', 'evidence' => 'versión de otro proyecto', 'link' => 'https://x.test'])->assertNotFound();

        // Otra organización: ni los ve, ni los avisos, ni con SQL directo.
        $other = $this->makeOrg('andina');
        $outsider = $this->makeMember($other, 'revision');
        $this->actingInOrg($outsider, $other)->getJson('/api/proyectos/PCL/seguridad/hallazgos')->assertNotFound();
        $this->getJson('/api/proyectos/PCL/entrega')->assertNotFound();
        $this->assertSame([], $this->getJson('/api/entregas')->json('data.rows'));
        $notice = $this->asSystem(fn () => Notice::where('user_id', $this->leader->id)->value('id'));
        $this->postJson("/api/avisos/{$notice}/leido")->assertNotFound();
        app(OrgContext::class)->setOrg($other->id);
        foreach (['findings', 'finding_events', 'notices', 'delivery_checks', 'delivery_overrides'] as $table) {
            $this->assertSame([], DB::select("select id from {$table}"), $table);
        }
    }

    public function test_semaphore_home_notices_and_preferences(): void
    {
        $this->scan(['opengrep.sarif']);
        $rows = $this->getJson('/api/entregas')->assertOk()->json('data.rows');
        $this->assertSame('rojo', $rows[0]['light']);
        $this->assertSame('2.4', $rows[0]['version']);
        $home = $this->getJson('/api/inicio')->assertOk();
        $this->assertSame(1, collect($home->json('data.metrics'))->firstWhere('key', 'red')['value']);

        // Aviso de entrega 2 días antes (de fábrica, 3 días), una sola vez.
        $this->artisan('tfa:delivery-daily')->assertSuccessful();
        $this->artisan('tfa:delivery-daily')->assertSuccessful();
        $this->assertSame(1, $this->asSystem(fn () => Notice::where('user_id', $this->leader->id)->where('kind', 'delivery_warning')->count()));

        $this->assertGreaterThan(0, $this->getJson('/api/avisos')->json('data.unread'));
        $this->postJson('/api/avisos/leidos')->assertOk();
        $this->assertSame(0, $this->getJson('/api/avisos')->json('data.unread'));

        $this->putJson('/api/avisos/preferencias', ['email_off' => ['account_locked']])->assertStatus(422); // no se apaga
        $this->putJson('/api/avisos/preferencias', ['email_off' => ['delivery_warning']])->assertOk();
        $this->assertFalse(collect($this->getJson('/api/avisos/preferencias')->json('data'))->firstWhere('kind', 'delivery_warning')['email']);
    }

    public function test_delivery_settings_are_validated_and_only_for_admins(): void
    {
        $this->putJson('/api/org/seguridad-entrega', $this->settings())->assertForbidden();
        $admin = $this->withMfa($this->makeMember($this->org, 'admin'));
        $this->actingInOrg($admin, $this->org)->putJson('/api/org/seguridad-entrega', ['sla_critica' => 40] + $this->settings())->assertStatus(422); // crítica > alta
        $this->putJson('/api/org/seguridad-entrega', ['sla_critica' => 3, 'block_from' => 'critica'] + $this->settings())->assertOk();
        $this->assertSame(3, $this->getJson('/api/org/configuracion')->json('data.delivery.sla_critica'));

        // El plazo nuevo se aplica a los hallazgos nuevos.
        $this->actingInOrg($this->leader, $this->org);
        $this->scan(['opengrep.sarif']);
        $this->assertSame(today()->addDays(3)->toDateString(), $this->sql()->due_on->toDateString());
    }

    private function settings(): array
    {
        return ['sla_critica' => 7, 'sla_alta' => 30, 'sla_media' => 90, 'sla_baja' => 180, 'cvss_critical' => 9, 'cvss_high' => 7, 'epss_high' => 10, 'block_from' => 'alta', 'warn_days' => 3, 'scan_timeout' => 30];
    }

    private function scan(array $fixtures): void
    {
        $this->scanRaw(array_map(fn ($f) => UploadedFile::fake()->createWithContent($f, file_get_contents(base_path("tests/fixtures/security/{$f}"))), $fixtures));
    }

    private function scanRaw(array $files): void
    {
        $plain = 'tfc_'.bin2hex(random_bytes(20));
        $this->asSystem(fn () => CiToken::forceCreate(['org_id' => $this->org->id, 'project_id' => Project::where('org_id', $this->org->id)->where('key', 'PCL')->value('id'), 'name' => 'CI', 'prefix' => substr($plain, 0, 8), 'token_hash' => hash('sha256', $plain), 'expires_at' => now()->addYear()]));
        $saved = $this->defaultHeaders;
        $user = auth()->user();
        $this->flushSession();
        app('auth')->forgetGuards();
        $this->withHeaders(['Authorization' => "Bearer {$plain}", 'Accept' => 'application/json', 'Origin' => '', 'Referer' => ''])->post('/api/v1/escaneos', ['files' => $files])->assertStatus(202);
        $this->defaultHeaders = $saved;
        if ($user) {
            $this->actingInOrg($user, $this->org);
        }
    }

    private function fresh(Finding $finding): Finding
    {
        return $this->asSystem(fn () => $finding->fresh());
    }

    private function sql(): Finding
    {
        return $this->asSystem(fn () => Finding::where('rule_id', 'like', '%tainted-sql%')->firstOrFail());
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
        $this->secrets[$user->id] = $mfa->start($user);
        $mfa->enable($user, Totp::code($this->secrets[$user->id], intdiv(time(), 30)));

        return $user->fresh();
    }

    private function code(User $user): string
    {
        // El paso siguiente (se acepta un paso de desfase): así no choca con el código usado al activar el 2FA.
        return Totp::code($this->secrets[$user->id], intdiv(time(), 30) + 1);
    }
}

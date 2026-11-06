<?php

namespace Tests\Feature;

use App\Models\AuditControl;
use App\Models\AuditReport;
use App\Models\AuditStandard;
use App\Models\Finding;
use App\Models\Organization;
use App\Models\Project;
use App\Models\Role;
use App\Models\SecAsset;
use App\Models\User;
use App\Models\UserMfa;
use App\Support\Auth\MfaService;
use App\Support\Auth\Totp;
use App\Support\Tenancy\OrgContext;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * S11 · Auditorías: catálogo de normas (ASVS 5.0 oficial por niveles), flujo con auditor y revisor
 * distintos, evidencia obligatoria, pentest con re-test, puntaje y dictamen, informe PDF inmutable con
 * huella y QR, verificación pública, corrección como versión nueva, revocación y portal del cliente.
 * Ataques: otra organización, rol sin permiso, el auditor intentando emitir, cliente con auditoría oculta.
 */
class AuditTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    private User $leader;

    private User $auditor;

    private User $reviewer;

    private int $asset;

    private string $secret = '';

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Storage::fake('local');
        $this->org = $this->makeOrg('gsc', 'GSC', 'interna');
        $this->leader = $this->makeMember($this->org, 'lider_proyectos');
        $this->actingInOrg($this->leader, $this->org)->postJson('/api/proyectos', ['name' => 'Portal de Pagos', 'key' => 'PCL', 'template' => 'scrum', 'lifecycle' => 'agil', 'visibility' => 'privado'])->assertCreated();
        $this->postJson('/api/proyectos/PCL/seguridad/activos', ['kind' => 'url', 'ref' => 'https://qa.pagos.example.com', 'criticality' => 'alta'])->assertCreated();
        $this->asset = (int) $this->asSystem(fn () => SecAsset::value('id'));
        $this->auditor = $this->addToProject('auditor');
        $this->reviewer = $this->withMfa($this->addToProject('revisor_auditoria'));
    }

    public function test_factory_catalog_has_nine_standards_and_official_asvs_by_level(): void
    {
        $this->assertSame(9, $this->asSystem(fn () => AuditStandard::whereNull('org_id')->count()));
        $asvs = $this->asSystem(fn () => AuditStandard::where('code', 'ASVS5')->first());
        $this->assertSame(345, $this->asSystem(fn () => AuditControl::where('standard_id', $asvs->id)->count()));
        $this->assertStringContainsString('CC BY-SA 4.0', $asvs->attribution);

        $list = $this->actingInOrg($this->auditor, $this->org)->getJson('/api/auditorias/normas')->assertOk();
        $row = collect($list->json('data.standards'))->firstWhere('code', 'ASVS5');
        $this->assertSame([1 => 70, 2 => 253, 3 => 345], array_map('intval', $row['levels']));
        $this->assertSame('V1 Codificación y saneamiento', $this->asSystem(fn () => AuditControl::where('code', 'V1.1.1')->value('chapter')));
    }

    public function test_own_standard_from_csv_is_private_to_the_org_and_factory_rows_are_read_only(): void
    {
        $admin = $this->withMfa($this->makeMember($this->org, 'admin'));
        $csv = UploadedFile::fake()->createWithContent('norma.csv', "código;título;capítulo\nP-01;Política de claves vigente;Gobierno\nP-02;Revisión anual de accesos;Gobierno\n");
        $this->actingInOrg($admin, $this->org)->post('/api/auditorias/normas', ['code' => 'pol-int', 'name' => 'Política interna', 'dimension' => 'procesos', 'file' => $csv], ['Accept' => 'application/json'])->assertCreated();
        $this->actingInOrg($this->auditor, $this->org)->post('/api/auditorias/normas', ['code' => 'X', 'name' => 'X', 'dimension' => 'procesos', 'file' => $csv], ['Accept' => 'application/json'])->assertForbidden();

        // Umbrales del dictamen: solo quien administra la organización; «observaciones» por debajo de «aprobado».
        $this->actingInOrg($admin, $this->org)->putJson('/api/org/auditorias', ['pass' => 70, 'observe' => 75, 'validity_months' => 6])->assertStatus(422);
        $this->putJson('/api/org/auditorias', ['pass' => 70, 'observe' => 50, 'validity_months' => 6])->assertOk();
        $this->assertSame(70, $this->getJson('/api/org/configuracion')->json('data.audits.pass'));
        $this->actingInOrg($this->auditor, $this->org)->putJson('/api/org/auditorias', ['pass' => 90, 'observe' => 50, 'validity_months' => 6])->assertForbidden();

        $other = $this->makeOrg('otra', 'Otra');
        $outsider = $this->withMfa($this->makeMember($other, 'admin'));
        $codes = collect($this->actingInOrg($outsider, $other)->getJson('/api/auditorias/normas')->json('data.standards'))->pluck('code');
        $this->assertNotContains('POL-INT', $codes);
        $this->assertContains('OWASP10', $codes);

        // Por SQL: con el contexto de otra organización no se crean normas de fábrica ni se cambian.
        $this->expectException(QueryException::class);
        app(OrgContext::class)->runForOrg($other->id, fn () => DB::table('audit_standards')->insert(['org_id' => null, 'code' => 'FAKE', 'name' => 'x', 'dimension' => 'seguridad', 'has_levels' => false]));
    }

    public function test_full_flow_issue_verify_correct_and_revoke(): void
    {
        $id = $this->createAudit();

        // El auditor no puede ser el revisor.
        $this->actingInOrg($this->auditor, $this->org)->putJson("/api/auditorias/{$id}", ['reviewer_id' => $this->auditor->id])->assertStatus(422);

        $this->postJson("/api/auditorias/{$id}/controles/".$this->controlId('OWASP10', 'A01'), ['result' => 'cumple'])->assertStatus(422); // aún planificada
        $this->postJson("/api/auditorias/{$id}/estado", ['action' => 'iniciar'])->assertOk();

        // Evidencia obligatoria si no cumple o es parcial.
        $a03 = $this->controlId('OWASP10', 'A03');
        $this->postJson("/api/auditorias/{$id}/controles/{$a03}", ['result' => 'no_cumple'])->assertStatus(422)->assertJsonValidationErrors('evidence');
        $this->postJson("/api/auditorias/{$id}/controles/{$a03}", ['result' => 'no_cumple', 'evidence' => 'Inyección en /buscar?q='])->assertOk();

        // Pentest con evidencia y re-test.
        $evidence = UploadedFile::fake()->createWithContent('peticion.txt', "GET /pagos/1002\n200 OK");
        $res = $this->post("/api/auditorias/{$id}/pentest", ['asset_id' => $this->asset, 'title' => 'IDOR en consulta de pagos ajenos', 'severity' => 'critica', 'cwe' => 'CWE-639', 'file' => $evidence], ['Accept' => 'application/json'])->assertCreated();
        $pentest = $res->json('data.id');
        $finding = $this->asSystem(fn () => Finding::find($pentest));
        $this->assertSame('pentest', $finding->engine);
        $this->assertNotNull($finding->due_on);

        // No se envía con pendientes.
        $this->postJson("/api/auditorias/{$id}/estado", ['action' => 'enviar'])->assertStatus(422);
        $pending = collect($this->getJson("/api/auditorias/{$id}/controles?filter=pendiente")->json('data.controls'))->pluck('id')->all();
        $this->postJson("/api/auditorias/{$id}/controles/lote", ['control_ids' => $pending, 'result' => 'cumple', 'evidence' => 'Revisado'])->assertOk();
        $this->putJson("/api/auditorias/{$id}", ['summary' => 'La aplicación cumple casi todo; hay una inyección y un IDOR.'])->assertOk();

        // Con un crítico abierto incluido no puede ser Aprobado.
        $score = $this->getJson("/api/auditorias/{$id}")->json('data.score');
        $this->assertGreaterThanOrEqual(80, $score['total']);
        $this->assertSame('observaciones', $score['verdict']);
        $this->assertTrue($score['capped']);

        $this->postJson("/api/auditorias/{$id}/estado", ['action' => 'enviar'])->assertOk();
        $this->putJson("/api/auditorias/{$id}", ['title' => 'Otro'])->assertStatus(422); // ya no se edita

        // El auditor no emite; el revisor sí, con su segundo factor.
        $this->postJson("/api/auditorias/{$id}/estado", ['action' => 'emitir', 'code' => '000000'])->assertForbidden();
        $this->actingInOrg($this->reviewer, $this->org)->postJson("/api/auditorias/{$id}/estado", ['action' => 'emitir', 'code' => '000000'])->assertStatus(422);
        $this->postJson("/api/auditorias/{$id}/estado", ['action' => 'emitir', 'code' => $this->code($this->reviewer)])->assertOk();

        $report = $this->asSystem(fn () => AuditReport::where('audit_id', $id)->first());
        $pdf = Storage::disk('local')->get($report->path);
        $this->assertStringStartsWith('%PDF', $pdf);
        $this->assertSame(hash('sha256', $pdf), $report->sha256);
        $this->assertSame('observaciones', $report->verdict);

        // El informe emitido no se cambia ni se borra (base de datos).
        foreach ([fn () => DB::table('audit_reports')->where('id', $report->id)->update(['verdict' => 'aprobado']), fn () => DB::table('audit_reports')->where('id', $report->id)->delete()] as $attempt) {
            try {
                DB::transaction(fn () => $this->asSystem($attempt));
                $this->fail('Se pudo cambiar o borrar un informe emitido.');
            } catch (QueryException) {
            }
        }

        // Verificación pública sin sesión: solo datos del informe, nada técnico.
        $this->app['auth']->forgetGuards();
        $public = $this->getJson("/api/verificar/{$report->token}")->assertOk();
        $public->assertJsonPath('data.state', 'vigente')->assertJsonPath('data.sha256', $report->sha256)->assertJsonPath('data.client', 'Comercial Andina SAC');
        $this->assertStringNotContainsString('IDOR', $public->getContent());
        $this->getJson('/api/verificar/'.str_repeat('a', 48))->assertNotFound();

        // Corrección = versión nueva; la anterior queda «reemplazada».
        $this->actingInOrg($this->reviewer, $this->org)->postJson("/api/auditorias/{$id}/estado", ['action' => 'corregir', 'note' => 'Falta el anexo del pentest'])->assertOk();
        $this->actingInOrg($this->auditor, $this->org)->patchJson("/api/auditorias/{$id}/hallazgos/{$pentest}", ['retest' => 'corregido'])->assertOk();
        $this->assertSame('cerrado', $this->asSystem(fn () => Finding::find($pentest)->status));
        $this->postJson("/api/auditorias/{$id}/estado", ['action' => 'enviar'])->assertOk();
        $this->actingInOrg($this->reviewer, $this->org)->postJson("/api/auditorias/{$id}/estado", ['action' => 'emitir', 'code' => $this->code($this->reviewer)])->assertOk();
        $this->getJson("/api/verificar/{$report->token}")->assertJsonPath('data.state', 'reemplazado')->assertJsonPath('data.replaced_by', 2);
        $v2 = $this->asSystem(fn () => AuditReport::where('audit_id', $id)->where('version', 2)->first());
        $this->assertSame('aprobado', $v2->verdict); // ya no hay crítico abierto

        // Revocar pide motivo y segundo factor; la página del QR muestra «Revocado».
        $this->postJson("/api/auditorias/{$id}/estado", ['action' => 'revocar', 'reason' => 'corto', 'code' => $this->code($this->reviewer)])->assertStatus(422);
        $this->postJson("/api/auditorias/{$id}/estado", ['action' => 'revocar', 'reason' => 'Se detectó una vulnerabilidad crítica posterior a la emisión.', 'code' => $this->code($this->reviewer)])->assertOk();
        $this->getJson("/api/verificar/{$v2->token}")->assertJsonPath('data.state', 'revocado');
        $this->getJson("/api/auditorias/{$id}/informes/{$v2->id}/pdf")->assertOk()->assertHeader('Content-Type', 'application/pdf');
    }

    public function test_a_platform_superadmin_is_never_offered_or_accepted_as_auditor_or_reviewer(): void
    {
        // El superadministrador también es Administrador de la organización (como en producción).
        $super = $this->makeMember($this->org, 'admin', ['is_platform_admin' => true, 'name' => 'Súper Admin']);
        $options = $this->actingInOrg($this->auditor, $this->org)->getJson('/api/auditorias/opciones/PCL')->assertOk();
        $offered = collect($options->json('data.auditors'))->merge($options->json('data.reviewers'))->pluck('id');
        $this->assertNotContains($super->id, $offered);
        $this->assertContains($this->auditor->id, $offered);

        $this->actingInOrg($this->auditor, $this->org)->postJson('/api/auditorias', ['auditor_id' => $super->id] + $this->payload())
            ->assertStatus(422)->assertJsonValidationErrors('auditor_id');
        $this->postJson('/api/auditorias', ['reviewer_id' => $super->id] + $this->payload())
            ->assertStatus(422)->assertJsonPath('message', 'Un superadministrador no puede ser auditor ni revisor de una auditoría.');
    }

    public function test_client_portal_sees_only_visible_audits_without_technical_detail(): void
    {
        $id = $this->createAudit();
        $client = $this->addToProject('cliente_auditado');

        $this->actingInOrg($client, $this->org)->getJson('/api/portal')->assertOk()->assertJsonCount(0, 'data.audits');
        $this->getJson("/api/portal/{$id}")->assertNotFound();
        $this->getJson("/api/auditorias/{$id}")->assertNotFound();
        $this->getJson('/api/auditorias')->assertOk()->assertJsonCount(0, 'data.audits');

        $this->actingInOrg($this->auditor, $this->org)->putJson("/api/auditorias/{$id}", ['visible_to_client' => true])->assertOk();
        $this->postJson("/api/auditorias/{$id}/estado", ['action' => 'iniciar'])->assertOk();
        $this->post("/api/auditorias/{$id}/pentest", ['asset_id' => $this->asset, 'title' => 'Sesión que no expira', 'severity' => 'media', 'location' => '/salir'], ['Accept' => 'application/json'])->assertCreated();

        $portal = $this->actingInOrg($client, $this->org)->getJson('/api/portal')->assertOk();
        $portal->assertJsonCount(1, 'data.audits')->assertJsonPath('data.audits.0.report', null);
        $this->getJson('/api/auditorias/acceso')->assertOk()->assertJsonPath('data.team', false)->assertJsonPath('data.portal', true);
        $detail = $this->getJson("/api/portal/{$id}")->assertOk();
        $this->assertSame([], $detail->json('data.findings')); // sin informe emitido todavía
        $this->postJson("/api/auditorias/{$id}/comentarios", ['body' => '¿Cuándo estará el informe?'])->assertCreated();
        $this->assertStringNotContainsString('/salir', $this->getJson("/api/portal/{$id}")->getContent());
        $this->postJson("/api/auditorias/{$id}/estado", ['action' => 'enviar'])->assertNotFound();
    }

    public function test_attacks_other_org_and_roles_without_permission(): void
    {
        $id = $this->createAudit();
        $dev = $this->addToProject('dev');
        $this->actingInOrg($dev, $this->org)->getJson("/api/auditorias/{$id}")->assertNotFound();
        $this->getJson('/api/reportes/auditorias')->assertOk()->assertJsonCount(0, 'data.rows');
        $this->assertNotContains('auditorias', collect($this->getJson('/api/reportes')->json('data.templates'))->pluck('key'));
        $this->actingInOrg($this->auditor, $this->org)->getJson('/api/reportes/auditorias')->assertOk()->assertJsonCount(1, 'data.rows')->assertJsonPath('data.rows.0.5', 'Planificada');
        $this->actingInOrg($dev, $this->org);
        $this->postJson('/api/auditorias', $this->payload())->assertForbidden();

        $other = $this->makeOrg('otra', 'Otra');
        $outsider = $this->withMfa($this->makeMember($other, 'admin'));
        $this->actingInOrg($outsider, $other)->getJson("/api/auditorias/{$id}")->assertNotFound();
        $this->getJson('/api/auditorias')->assertOk()->assertJsonCount(0, 'data.audits');
        $this->postJson("/api/auditorias/{$id}/comentarios", ['body' => 'hola'])->assertNotFound();

        // Un activo fuera del alcance no recibe pentest.
        $this->actingInOrg($this->leader, $this->org)->postJson('/api/proyectos/PCL/seguridad/activos', ['kind' => 'url', 'ref' => 'https://otro.example.com', 'criticality' => 'baja'])->assertCreated();
        $outside = (int) $this->asSystem(fn () => SecAsset::orderByDesc('id')->value('id'));
        $this->actingInOrg($this->auditor, $this->org)->postJson("/api/auditorias/{$id}/estado", ['action' => 'iniciar'])->assertOk();
        $this->postJson("/api/auditorias/{$id}/pentest", ['asset_id' => $outside, 'title' => 'x', 'severity' => 'baja'])->assertStatus(422);

        // El revisor no evalúa controles (independencia).
        $this->actingInOrg($this->reviewer, $this->org)->postJson("/api/auditorias/{$id}/controles/".$this->controlId('OWASP10', 'A01'), ['result' => 'cumple'])->assertForbidden();
    }

    private function createAudit(): int
    {
        $res = $this->actingInOrg($this->auditor, $this->org)->postJson('/api/auditorias', $this->payload())->assertCreated();
        $this->assertMatchesRegularExpression('/^AUD-\d{4}-001$/', $res->json('data.code'));

        return (int) $res->json('data.id');
    }

    /** @return array<string, mixed> */
    private function payload(): array
    {
        $ids = $this->asSystem(fn () => AuditStandard::whereIn('code', ['OWASP10', 'ISO25010'])->pluck('id', 'code'));
        $projectId = $this->asSystem(fn () => Project::where('key', 'PCL')->value('id'));

        return [
            'project_id' => $projectId, 'title' => 'Seguridad Portal de Pagos 2.4', 'client_name' => 'Comercial Andina SAC', 'provider_name' => 'DevSur SAC',
            'auditor_id' => $this->auditor->id, 'reviewer_id' => $this->reviewer->id, 'asset_ids' => [$this->asset],
            'standards' => [['id' => $ids['OWASP10']], ['id' => $ids['ISO25010']]], 'scope' => 'Aplicación web de QA.', 'out_of_scope' => 'Pruebas de carga.',
        ];
    }

    private function controlId(string $standard, string $code): int
    {
        return (int) $this->asSystem(fn () => AuditControl::whereHas('standard', fn ($q) => $q->where('code', $standard)->whereNull('org_id'))->where('code', $code)->value('id'));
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
        $this->secret = $mfa->start($user);
        $mfa->enable($user, Totp::code($this->secret, intdiv(time(), 30)));

        return $user->fresh();
    }

    /** Código válido del revisor: cada código se usa una vez, así que se libera el último paso usado. */
    private function code(User $user): string
    {
        $this->asSystem(fn () => UserMfa::where('user_id', $user->id)->update(['last_used_step' => null]));
        $user->unsetRelation('mfa');

        return Totp::code($this->secret, intdiv(time(), 30));
    }
}

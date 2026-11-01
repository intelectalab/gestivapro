<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\AuditStandard;
use App\Models\Finding;
use App\Models\Organization;
use App\Models\Project;
use App\Models\RepoCommit;
use App\Models\RepoPullRequest;
use App\Models\Repository;
use App\Models\Role;
use App\Models\SbomComponent;
use App\Models\SecAsset;
use App\Models\User;
use App\Models\Vendor;
use App\Support\Ai\AiRisk;
use App\Support\Auth\MfaService;
use App\Support\Auth\Totp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * S12 · Proveedores, riesgo del código hecho con IA, dependencias sospechosas y asistente con
 * clave propia. Ataques: otra organización, roles sin permiso, la clave nunca vuelve al navegador
 * y al proveedor de IA solo sale el fragmento recortado del hallazgo (nunca un secreto).
 */
class AiAndVendorsTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    private User $leader;

    private int $asset;

    private int $projectId;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Storage::fake('local');
        $this->org = $this->makeOrg('gsc', 'GSC', 'interna');
        $this->leader = $this->makeMember($this->org, 'lider_proyectos');
        $this->actingInOrg($this->leader, $this->org)->postJson('/api/proyectos', ['name' => 'Portal', 'key' => 'PCL', 'template' => 'scrum', 'lifecycle' => 'agil', 'visibility' => 'privado'])->assertCreated();
        $this->postJson('/api/proyectos/PCL/seguridad/activos', ['kind' => 'repo', 'ref' => 'https://github.com/pcl/portal', 'criticality' => 'alta', 'branch' => 'main'])->assertCreated();
        $this->asset = (int) $this->asSystem(fn () => SecAsset::value('id'));
        $this->projectId = (int) $this->asSystem(fn () => Project::where('key', 'PCL')->value('id'));
    }

    public function test_vendor_names_are_unified_and_scored_from_issued_audits(): void
    {
        $auditor = $this->addToProject('auditor');
        $reviewer = $this->addToProject('revisor_auditoria');
        $ids = [];
        foreach (['DevSur SAC', 'devsur s.a.c.'] as $name) {
            $ids[] = $this->actingInOrg($auditor, $this->org)->postJson('/api/auditorias', [
                'project_id' => $this->projectId, 'title' => 'Prueba '.$name, 'client_name' => 'Andina', 'provider_name' => $name,
                'auditor_id' => $auditor->id, 'reviewer_id' => $reviewer->id, 'asset_ids' => [$this->asset],
                'standards' => [['id' => $this->asSystem(fn () => AuditStandard::where('code', 'OWASP10')->value('id'))]],
            ])->assertCreated()->json('data.id');
        }
        $this->assertSame(1, $this->asSystem(fn () => Vendor::count()));

        $list = $this->getJson('/api/proveedores')->assertOk();
        $list->assertJsonCount(1, 'data.vendors')->assertJsonPath('data.vendors.0.audits', 2)->assertJsonPath('data.vendors.0.score', null);
        $vendor = $list->json('data.vendors.0.id');
        $this->getJson("/api/proveedores/{$vendor}")->assertOk()->assertJsonCount(2, 'data.history');

        // Un desarrollador no ve proveedores; otra organización tampoco.
        $dev = $this->addToProject('dev');
        $this->actingInOrg($dev, $this->org)->getJson('/api/proveedores')->assertForbidden();
        $other = $this->makeOrg('otra', 'Otra');
        $outsider = $this->withMfa($this->makeMember($other, 'admin'));
        $this->actingInOrg($outsider, $other)->getJson("/api/proveedores/{$vendor}")->assertNotFound();
        $this->getJson('/api/reportes/proveedores')->assertOk()->assertJsonCount(0, 'data.rows');
        $this->actingInOrg($auditor, $this->org)->getJson('/api/reportes/proveedores')->assertOk()->assertJsonPath('data.rows.0.0', 'DevSur SAC');
    }

    public function test_ai_risk_index_combines_the_four_signals(): void
    {
        $repo = $this->asSystem(fn () => Repository::forceCreate(['org_id' => $this->org->id, 'project_id' => $this->projectId, 'provider' => 'github', 'owner' => 'pcl', 'name' => 'portal', 'default_branch' => 'main', 'hook_token' => str_repeat('a', 40), 'large_pr_lines' => 400]));
        $this->asSystem(function () use ($repo) {
            foreach ([[600, 'pendiente'], [900, 'pendiente'], [500, 'aprobada'], [50, 'pendiente']] as $i => [$lines, $review]) {
                RepoPullRequest::forceCreate(['org_id' => $this->org->id, 'repository_id' => $repo->id, 'number' => $i + 1, 'title' => 'PR', 'state' => 'fusionado', 'additions' => $lines, 'deletions' => 0, 'review_state' => $review, 'opened_at' => now()->subDays(3), 'merged_at' => now()->subDays(2)]);
            }
            foreach (['Arregla login', "Agrega pagos\n\nCo-Authored-By: Claude <noreply@anthropic.com>", "Refactor\n\nCo-authored-by: GitHub Copilot <copilot@github.com>", 'Docs'] as $i => $msg) {
                RepoCommit::forceCreate(['org_id' => $this->org->id, 'repository_id' => $repo->id, 'sha' => str_pad((string) $i, 40, 'a'), 'message' => $msg, 'author_name' => 'Luis', 'committed_at' => now()->subDay()]);
            }
        });

        $risk = $this->getJson('/api/proyectos/PCL/riesgo-ia?days=30')->assertOk();
        $c = $risk->json('data.risk.components');
        $this->assertSame(2, $c['large_prs']['value']); // 2 de 3 grandes sin aprobación
        $this->assertSame(67, $c['large_prs']['pct']);
        $this->assertSame(2, $c['ai_commits']['value']);
        $this->assertSame(50, $c['ai_commits']['pct']);
        // 67·0,35 + 0·0,25 + 100·0,20 + 0·0,20 = 43,45 → 43 (medio)
        $this->assertSame(43, $risk->json('data.risk.score'));
        $this->assertSame('medio', $risk->json('data.risk.level'));
        $this->assertCount(6, $risk->json('data.risk.trend'));
        $this->assertStringContainsString('400 líneas', $risk->json('data.risk.suggestion'));

        $client = $this->addToProject('cliente');
        $this->actingInOrg($client, $this->org)->getJson('/api/proyectos/PCL/riesgo-ia')->assertForbidden();
        $this->assertSame(AiRisk::HIGH, 60);
    }

    public function test_suspicious_dependencies_open_and_close_findings_sending_only_names(): void
    {
        $add = fn (string $name, string $eco) => $this->asSystem(fn () => SbomComponent::forceCreate(['org_id' => $this->org->id, 'project_id' => $this->projectId, 'asset_id' => $this->asset, 'name' => $name, 'version' => '1.0.0', 'ecosystem' => $eco, 'license' => 'MIT', 'license_status' => 'permitida', 'first_seen_at' => now()]));
        $add('reqeusts', 'pypi');      // parecido a requests
        $add('axios', 'npm');          // conocido
        $add('pagos-helper-ai', 'npm'); // no existe
        $add('fresh-lib', 'npm');      // recién publicado
        $add('preact', 'npm');         // parecido a react, pero legítimo
        Http::fake([
            'registry.npmjs.org/pagos-helper-ai' => Http::response([], 404),
            'registry.npmjs.org/fresh-lib' => Http::response(['time' => ['created' => now()->subDays(5)->toIso8601String()]]),
            'registry.npmjs.org/preact' => Http::response(['time' => ['created' => '2015-09-11T00:00:00Z']]),
            '*' => Http::response([], 500),
        ]);

        $this->artisan('tfa:ai-watch')->assertSuccessful();
        $this->artisan('tfa:ai-watch')->assertSuccessful(); // no duplica
        $found = $this->asSystem(fn () => Finding::where('engine', 'dependencias')->orderBy('package')->get());
        $this->assertSame(['fresh-lib', 'pagos-helper-ai', 'reqeusts'], $found->pluck('package')->all());
        $this->assertTrue($found->every(fn ($f) => $f->priority === 'alta' && $f->status === 'nuevo'));
        $this->assertStringContainsString('requests', $found->firstWhere('package', 'reqeusts')->title);
        Http::assertNotSent(fn (HttpRequest $r) => str_contains($r->url(), 'axios') || str_contains($r->body(), '1.0.0'));

        $this->asSystem(fn () => SbomComponent::where('name', 'reqeusts')->delete());
        $this->artisan('tfa:ai-watch')->assertSuccessful();
        $this->assertSame('cerrado', $this->asSystem(fn () => Finding::where('package', 'reqeusts')->value('status')));
    }

    public function test_assistant_uses_org_key_sends_only_the_trimmed_finding_and_respects_permissions(): void
    {
        $finding = $this->asSystem(fn () => Finding::forceCreate(['org_id' => $this->org->id, 'project_id' => $this->projectId, 'asset_id' => $this->asset, 'fingerprint' => str_repeat('b', 64), 'title' => 'Inyección SQL en búsqueda de pagos', 'category' => 'sast', 'engine' => 'opengrep', 'cwe' => 'CWE-89', 'severity' => 'critica', 'priority' => 'critica', 'status' => 'nuevo', 'file' => 'app/Pagos/Buscar.php', 'line' => 12, 'snippet' => implode("\n", array_map(fn ($i) => "línea {$i}", range(1, 60))), 'first_seen_at' => now(), 'last_seen_at' => now()]));
        $secret = $this->asSystem(fn () => Finding::forceCreate(['org_id' => $this->org->id, 'project_id' => $this->projectId, 'asset_id' => $this->asset, 'fingerprint' => str_repeat('c', 64), 'title' => 'Clave de AWS en el código', 'category' => 'secreto', 'engine' => 'gitleaks', 'severity' => 'critica', 'priority' => 'critica', 'status' => 'nuevo', 'snippet' => 'AKIA-NO-DEBE-SALIR', 'first_seen_at' => now(), 'last_seen_at' => now()]));

        // Apagado de fábrica.
        $this->postJson("/api/proyectos/PCL/seguridad/hallazgos/{$finding->id}/asistente")->assertStatus(422);

        $admin = $this->withMfa($this->makeMember($this->org, 'admin'));
        $this->actingInOrg($admin, $this->org)->putJson('/api/org/asistente', ['enabled' => true, 'provider' => 'anthropic', 'model' => 'claude-opus-5-5', 'daily_limit' => 2])->assertStatus(422);
        $this->putJson('/api/org/asistente', ['enabled' => true, 'provider' => 'anthropic', 'model' => 'claude-opus-5-5', 'api_key' => 'sk-ant-prueba-1234567890', 'daily_limit' => 2])->assertOk();
        $cfg = $this->getJson('/api/org/asistente')->assertOk();
        $cfg->assertJsonPath('data.has_key', true);
        $this->assertStringNotContainsString('sk-ant-prueba', $cfg->getContent());
        $this->assertStringNotContainsString('sk-ant-prueba', json_encode($this->asSystem(fn () => AuditLog::where('action', 'settings.ai')->get()->pluck('after'))));
        $this->actingInOrg($this->leader, $this->org)->putJson('/api/org/asistente', ['enabled' => false, 'daily_limit' => 1])->assertForbidden();

        Http::fake(['api.anthropic.com/*' => Http::response(['content' => [['type' => 'text', 'text' => 'Usa una consulta preparada.']], 'stop_reason' => 'end_turn'])]);
        $this->actingInOrg($this->leader, $this->org)->postJson("/api/proyectos/PCL/seguridad/hallazgos/{$finding->id}/asistente")->assertOk()
            ->assertJsonPath('data.text', 'Usa una consulta preparada.')->assertJsonPath('data.label', 'Generado por IA · revisar antes de usar');
        Http::assertSent(function (HttpRequest $r) {
            $prompt = $r['messages'][0]['content'];

            return $r->hasHeader('x-api-key', 'sk-ant-prueba-1234567890') && $r['model'] === 'claude-opus-5-5'
                && str_contains($prompt, 'línea 40') && ! str_contains($prompt, 'línea 41') && str_contains($prompt, 'Buscar.php') && ! str_contains($prompt, 'app/Pagos');
        });
        $this->postJson("/api/proyectos/PCL/seguridad/hallazgos/{$secret->id}/asistente")->assertOk();
        Http::assertNotSent(fn (HttpRequest $r) => str_contains($r->body(), 'AKIA-NO-DEBE-SALIR'));
        $this->assertSame(2, $this->asSystem(fn () => AuditLog::where('action', 'ai.suggest')->count()));

        // Límite diario.
        $this->postJson("/api/proyectos/PCL/seguridad/hallazgos/{$finding->id}/asistente")->assertStatus(422)->assertJsonPath('message', 'Se llegó al límite de 2 consultas de hoy para la organización.');

        // Sin «Atender hallazgos» no se pide; otra organización no llega al hallazgo.
        $analyst = $this->addToProject('analista');
        $this->actingInOrg($analyst, $this->org)->postJson("/api/proyectos/PCL/seguridad/hallazgos/{$finding->id}/asistente")->assertForbidden();
        $other = $this->makeOrg('otra', 'Otra');
        $outsider = $this->withMfa($this->makeMember($other, 'admin'));
        $this->actingInOrg($outsider, $other)->postJson("/api/proyectos/PCL/seguridad/hallazgos/{$finding->id}/asistente")->assertNotFound();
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

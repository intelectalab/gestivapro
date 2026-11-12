<?php

namespace Tests\Feature;

use App\Models\CiToken;
use App\Models\DefectOccurrence;
use App\Models\DefectPattern;
use App\Models\Delivery;
use App\Models\Finding;
use App\Models\IssueType;
use App\Models\Label;
use App\Models\Organization;
use App\Models\OrgRule;
use App\Models\Project;
use App\Models\Role;
use App\Models\User;
use App\Support\Auth\MfaService;
use App\Support\Auth\Totp;
use App\Support\Defects\Defects;
use App\Support\Tenancy\OrgContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * S34b · Errores recurrentes (LEC-01 a LEC-03) y arquitectura (ARQ-01): biblioteca por organización con curación,
 * reglas propias probadas por el runner antes de activarse y usadas solo para la organización del trabajo,
 * reincidencia por persona solo con el permiso, revisión de diseño en rutas sensibles y contrato de la API.
 */
class RecurringErrorsAndDesignTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    private User $leader;

    private int $projectId;

    private int $assetId;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Storage::fake('local');
        $this->org = $this->makeOrg('gsc', 'GSC', 'interna');
        $this->leader = $this->makeMember($this->org, 'lider_proyectos');
        $this->actingInOrg($this->leader, $this->org)->postJson('/api/proyectos', ['name' => 'Portal', 'key' => 'PCL', 'template' => 'scrum', 'lifecycle' => 'agil', 'visibility' => 'privado'])->assertCreated();
        $this->assetId = (int) $this->postJson('/api/proyectos/PCL/seguridad/activos', ['kind' => 'repo', 'ref' => 'https://github.com/pcl/portal', 'branch' => 'main', 'criticality' => 'alta'])->json('data.id');
        $this->projectId = (int) $this->asSystem(fn () => Project::where('org_id', $this->org->id)->where('key', 'PCL')->value('id'));
    }

    public function test_defect_library_curation_occurrences_and_recurrence_privacy(): void
    {
        $finding = $this->asSystem(fn () => Finding::forceCreate(['org_id' => $this->org->id, 'project_id' => $this->projectId, 'asset_id' => $this->assetId, 'fingerprint' => str_repeat('f', 64), 'title' => 'Inyección SQL', 'category' => 'sast', 'engine' => 'opengrep', 'severity' => 'alta', 'priority' => 'alta', 'status' => 'nuevo', 'assignee_id' => $this->leader->id, 'first_seen_at' => now(), 'last_seen_at' => now()]));
        $defect = ['title' => 'SQL armada con texto del usuario', 'root_cause' => 'Se concatena el parámetro en la consulta', 'pattern' => 'DB::select("..." . $x)', 'technology' => 'Laravel', 'impact' => 'alta', 'lesson' => 'Usar parámetros'];

        // Un desarrollador sin el permiso no ve la biblioteca.
        $dev = $this->addToProject('dev');
        $this->actingInOrg($dev, $this->org)->getJson('/api/defectos')->assertForbidden();

        $this->actingInOrg($this->leader, $this->org)->postJson('/api/defectos', $defect + ['project' => 'PCL', 'kind' => 'hallazgo', 'source_id' => $finding->id])->assertCreated()->assertJsonPath('data.status', 'borrador');
        $this->postJson('/api/defectos', $defect + ['project' => 'PCL', 'kind' => 'defecto', 'source_id' => 1])->assertStatus(422); // no existe la incidencia
        $type = $this->asSystem(fn () => IssueType::where('org_id', $this->org->id)->where('key', 'bug')->value('id'));
        $this->postJson('/api/proyectos/PCL/incidencias', ['type_id' => $type, 'title' => 'Cobro duplicado en producción'])->assertCreated();
        $this->postJson('/api/defectos', $defect + ['project' => 'PCL', 'kind' => 'defecto', 'source_id' => 1])->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'defecto-produccion'));
        $label = $this->asSystem(fn () => Label::where('project_id', $this->projectId)->where('name', 'defecto-produccion')->value('id'));
        $this->patchJson('/api/proyectos/PCL/incidencias/1', ['label_ids' => [$label]])->assertOk();
        $this->postJson('/api/defectos', $defect + ['project' => 'PCL', 'kind' => 'defecto', 'source_id' => 1])->assertCreated();

        $id = (int) $this->getJson('/api/defectos')->json('data.patterns.0.id');
        $this->postJson("/api/defectos/{$id}/curar")->assertOk();
        $this->travel(2)->days();
        $this->postJson("/api/defectos/{$id}/apariciones", ['project' => 'PCL', 'finding_id' => $finding->id])->assertCreated();

        $data = $this->getJson('/api/defectos')->assertOk()->json('data');
        $this->assertSame('curada', collect($data['patterns'])->firstWhere('id', $id)['status']);
        $this->assertSame(3, $data['recurrence']['total']);
        $this->assertSame(1, $data['recurrence']['recurring']);
        $this->assertSame('Laravel', $data['recurrence']['by_technology'][0]['label']);
        $this->assertNotNull($data['recurrence']['by_person']);

        // Otra organización no ve nada de esta biblioteca.
        $other = $this->makeOrg('otra', 'Otra');
        $outsider = $this->makeMember($other, 'lider_proyectos');
        $this->actingInOrg($outsider, $other)->postJson('/api/proyectos', ['name' => 'Otra app', 'key' => 'XXX', 'template' => 'scrum', 'lifecycle' => 'agil', 'visibility' => 'privado'])->assertCreated();
        $this->assertSame([], $this->getJson('/api/defectos')->assertOk()->json('data.patterns'));
    }

    public function test_org_rules_are_tested_by_the_runner_before_activation_and_only_serve_their_org(): void
    {
        $this->getJson('/api/defectos')->assertOk();
        $this->postJson('/api/defectos/reglas', ['language' => 'php', 'body' => "rules: [\n  bad", 'positive' => ['x'], 'negative' => ['y']])->assertStatus(422);
        $this->postJson('/api/defectos/reglas', ['language' => 'php', 'body' => "rules:\n  - message: x\n    pattern: \$X\n    fix: rm -rf", 'positive' => ['x'], 'negative' => ['y']])->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'no permitidas'));
        $body = "rules:\n  - id: cualquiera\n    message: Consulta SQL armada\n    severity: ERROR\n    pattern: DB::select(\"...\" . \$X)\n";
        $rule = $this->postJson('/api/defectos/reglas', ['language' => 'php', 'body' => $body, 'positive' => ['<?php DB::select("a" . $id);'], 'negative' => ['<?php DB::select("a ?", [$id]);']])->assertCreated()->json('data');
        $this->assertMatchesRegularExpression('/^gp-org-\d+$/', $rule['rule_id']);
        $this->assertSame('en_prueba', $rule['test_status']);
        $this->postJson("/api/defectos/reglas/{$rule['id']}", ['action' => 'aprobar'])->assertStatus(422); // no pasó sus casos

        // El runner de código toma la prueba; el DAST no. Un caso negativo detectado = falla.
        $this->runner($this->makeRunner('dast'))->postJson('/api/runner/prueba-regla')->assertNoContent();
        $code = $this->makeRunner('codigo');
        $test = $this->runner($code)->postJson('/api/runner/prueba-regla')->assertOk()->json('data');
        $this->assertSame('php', $test['extension']);
        $this->assertStringContainsString($rule['rule_id'], $test['body']);
        $this->runner($code)->postJson("/api/runner/prueba-regla/{$rule['id']}", ['positive_hits' => [1], 'negative_hits' => [1]])->assertOk();
        $this->assertSame('falla', $this->asSystem(fn () => OrgRule::find($rule['id']))->test_status);

        $this->actingInOrg($this->leader, $this->org)->postJson("/api/defectos/reglas/{$rule['id']}", ['action' => 'probar'])->assertOk();
        $this->runner($code)->postJson("/api/runner/prueba-regla/{$rule['id']}", ['positive_hits' => [1], 'negative_hits' => []])->assertOk();
        $this->actingInOrg($this->leader, $this->org)->postJson("/api/defectos/reglas/{$rule['id']}", ['action' => 'aprobar'])->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'otra persona'));
        $this->actingInOrg($this->addToProject('seguridad'), $this->org)->postJson("/api/defectos/reglas/{$rule['id']}", ['action' => 'aprobar'])->assertOk();
        $this->assertSame('activa', $this->asSystem(fn () => OrgRule::find($rule['id']))->status);

        // En un escaneo de esta organización el runner recibe la regla; el trabajo de otra organización no la recibe.
        $this->postJson('/api/proyectos/PCL/seguridad/escaneos', ['asset_id' => $this->assetId])->assertCreated();
        $job = $this->runner($code)->postJson('/api/runner/trabajo')->assertOk()->json('data');
        $this->assertStringContainsString($rule['rule_id'], $this->runner($code)->get("/api/runner/reglas?conjunto=propias&trabajo={$job['id']}")->assertOk()->getContent());

        $other = $this->makeOrg('otra', 'Otra');
        $outsider = $this->makeMember($other, 'lider_proyectos');
        $this->actingInOrg($outsider, $other)->postJson('/api/proyectos', ['name' => 'Otra app', 'key' => 'XXX', 'template' => 'scrum', 'lifecycle' => 'agil', 'visibility' => 'privado'])->assertCreated();
        $asset = (int) $this->postJson('/api/proyectos/XXX/seguridad/activos', ['kind' => 'repo', 'ref' => 'https://github.com/otra/x', 'branch' => 'main', 'criticality' => 'media'])->json('data.id');
        $this->postJson('/api/proyectos/XXX/seguridad/escaneos', ['asset_id' => $asset])->assertCreated();
        $job2 = $this->runner($code)->postJson('/api/runner/trabajo')->assertOk()->json('data');
        $this->assertSame('', trim($this->runner($code)->get("/api/runner/reglas?conjunto=propias&trabajo={$job2['id']}")->assertOk()->getContent()));

        // Un hallazgo nuevo que detecta la regla propia cuenta como reincidencia del defecto ligado.
        $this->asSystem(fn () => OrgRule::find($rule['id'])->forceFill(['pattern_id' => $this->asSystem(fn () => DefectPattern::forceCreate(['org_id' => $this->org->id, 'title' => 'SQL', 'root_cause' => 'x', 'pattern' => 'y', 'impact' => 'alta', 'source_kind' => 'manual'])->id)])->save());
        $f = $this->asSystem(fn () => Finding::forceCreate(['org_id' => $this->org->id, 'project_id' => $this->projectId, 'asset_id' => $this->assetId, 'fingerprint' => str_repeat('e', 64), 'title' => 'SQL', 'category' => 'sast', 'engine' => 'opengrep', 'rule_id' => 'taskflow.'.$rule['rule_id'], 'severity' => 'alta', 'priority' => 'alta', 'status' => 'nuevo', 'first_seen_at' => now(), 'last_seen_at' => now()]));
        $this->asSystem(fn () => app(OrgContext::class)->runForOrg($this->org->id, fn () => app(Defects::class)->recordFromFinding($f)));
        $this->assertTrue($this->asSystem(fn () => DefectOccurrence::where('finding_id', $f->id)->exists()));
    }

    public function test_sensitive_paths_need_an_independent_design_review_and_breaking_api_changes_fail(): void
    {
        $sha = str_repeat('a', 40);
        $delivery = $this->asSystem(fn () => Delivery::forceCreate(['org_id' => $this->org->id, 'project_id' => $this->projectId, 'asset_id' => $this->assetId, 'delivery_key' => "pr:{$this->assetId}:7", 'pr_number' => 7, 'title' => 'Cambia el login', 'head_sha' => $sha, 'state' => 'revision_automatica', 'gate' => 'pending', 'changed_files' => ['app/Http/Controllers/Auth/LoginController.php', 'README.md']]));
        $this->actingInOrg($this->leader, $this->org)->putJson('/api/proyectos/PCL/entregas/politica', ['gate_enabled' => true, 'risk_level' => 'alto'])->assertOk();
        $this->assertSame('na', $this->control($delivery->id, 'revision_diseno')['result']);

        $this->putJson('/api/proyectos/PCL/entregas/rutas-sensibles', ['paths' => [['path_glob' => 'app/Http/Controllers/Auth/**', 'reason' => 'Ingreso y sesiones']]])->assertOk();
        $c = $this->control($delivery->id, 'revision_diseno');
        $this->assertSame('fail', $c['result']);
        $this->assertTrue($c['required']);

        $review = ['threats' => 'Fuerza bruta y robo de sesión', 'data' => 'Contraseñas cifradas', 'permissions' => 'Ninguno nuevo', 'migration' => 'Sin migración', 'rollback' => 'Revertir el PR y limpiar sesiones'];
        $this->postJson("/api/proyectos/PCL/entregas/{$delivery->id}/revision-diseno", $review)->assertCreated();
        $this->assertSame('pending', $this->control($delivery->id, 'revision_diseno')['result']);
        $this->postJson("/api/proyectos/PCL/entregas/{$delivery->id}/revision-diseno/decidir", ['decision' => 'aprobada'])->assertStatus(422); // quien la escribió
        $approver = $this->addToProject('seguridad');
        $this->actingInOrg($approver, $this->org)->postJson("/api/proyectos/PCL/entregas/{$delivery->id}/revision-diseno/decidir", ['decision' => 'aprobada'])->assertOk();
        $this->assertSame('pass', $this->control($delivery->id, 'revision_diseno')['result']);
        $this->asSystem(fn () => Delivery::find($delivery->id)->forceFill(['head_sha' => str_repeat('b', 40)])->save());
        $this->assertSame('pending', $this->control($delivery->id, 'revision_diseno')['result']);
        $this->actingInOrg($approver, $this->org)->postJson("/api/proyectos/PCL/entregas/{$delivery->id}/revision-diseno/decidir", ['decision' => 'aprobada'])->assertOk();
        $this->assertSame('pass', $this->control($delivery->id, 'revision_diseno')['result']);
        $this->asSystem(fn () => Delivery::find($delivery->id)->forceFill(['head_sha' => $sha])->save());

        // Contrato de la API: sin API registrada no aplica; con un cambio incompatible enviado por el CI, falla.
        $this->assertSame('na', $this->control($delivery->id, 'contrato_api')['result']);
        $token = $this->ciToken();
        $changes = [['id' => 'request-parameter-type-changed', 'text' => 'el tipo de id cambió de string a integer', 'level' => 3, 'operation' => 'GET', 'path' => '/pagos/{id}'], ['id' => 'endpoint-added', 'text' => 'nuevo', 'level' => 1, 'operation' => 'POST', 'path' => '/pagos']];
        $this->flushSession();
        app('auth')->forgetGuards();
        $saved = $this->defaultHeaders;
        $this->withHeaders(['Authorization' => "Bearer {$token}", 'Accept' => 'application/json', 'Origin' => '', 'Referer' => ''])->post('/api/v1/contrato', ['commit' => $sha, 'pr' => 7, 'file' => UploadedFile::fake()->createWithContent('oasdiff.json', json_encode($changes))])->assertStatus(202)->assertJsonPath('data.breaking', 1);
        $this->withHeaders(['Authorization' => "Bearer {$token}", 'Accept' => 'application/json', 'Origin' => '', 'Referer' => ''])->post('/api/v1/contrato', ['commit' => $sha, 'file' => UploadedFile::fake()->createWithContent('x.json', '{"no": "lista"}')])->assertStatus(422);
        $this->defaultHeaders = $saved;
        $c = $this->control($delivery->id, 'contrato_api');
        $this->assertSame('fail', $c['result']);
        $this->assertStringContainsString('/pagos/{id}', $c['detail']);
    }

    private function control(int $id, string $control): array
    {
        return collect($this->actingInOrg($this->leader, $this->org)->getJson("/api/proyectos/PCL/entregas/{$id}")->assertOk()->json('data.controls'))->firstWhere('control', $control);
    }

    private function ciToken(): string
    {
        $plain = 'tfc_'.bin2hex(random_bytes(20));
        $this->asSystem(fn () => CiToken::forceCreate(['org_id' => $this->org->id, 'project_id' => $this->projectId, 'name' => 'CI', 'prefix' => substr($plain, 0, 8), 'token_hash' => hash('sha256', $plain), 'expires_at' => now()->addYear()]));

        return $plain;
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

    private function addToProject(string $roleKey): User
    {
        $user = $this->makeMember($this->org, 'usuario');
        $role = $this->asSystem(fn () => Role::where('org_id', $this->org->id)->where('scope', 'project')->where('key', $roleKey)->value('id'));
        $this->actingInOrg($this->leader, $this->org)->postJson('/api/proyectos/PCL/equipo', ['email' => $user->email, 'role_id' => $role])->assertCreated();
        if ($roleKey === 'seguridad') {
            $mfa = app(MfaService::class);
            $mfa->enable($user, Totp::code($mfa->start($user), intdiv(time(), 30)));
        }

        return $user->fresh();
    }
}

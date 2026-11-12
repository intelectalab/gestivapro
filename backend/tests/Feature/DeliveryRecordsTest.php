<?php

namespace Tests\Feature;

use App\Models\CiToken;
use App\Models\Delivery;
use App\Models\IssueType;
use App\Models\Notice;
use App\Models\Organization;
use App\Models\Project;
use App\Models\RepoPullRequest;
use App\Models\Repository;
use App\Models\Role;
use App\Models\User;
use App\Support\Delivery\Deliveries;
use App\Support\Tenancy\OrgContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * S28 · Entregas I: el expediente de cada pull request (ENT-01) y sus controles por nivel de riesgo con la
 * compuerta (ENT-02). Ataques: otro proyecto, otra organización, rol sin permiso, «no aplica» sin motivo.
 */
class DeliveryRecordsTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    private User $leader;

    private string $token;

    private int $assetId;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Storage::fake('local');
        $this->org = $this->makeOrg('gsc', 'GSC', 'interna');
        $this->leader = $this->makeMember($this->org, 'lider_proyectos');
        $this->actingInOrg($this->leader, $this->org)->postJson('/api/proyectos', ['name' => 'Portal', 'key' => 'PCL', 'template' => 'scrum', 'lifecycle' => 'agil', 'visibility' => 'privado'])->assertCreated();
        $this->assetId = $this->postJson('/api/proyectos/PCL/seguridad/activos', ['kind' => 'repo', 'ref' => 'https://github.com/pcl/portal', 'branch' => 'main', 'criticality' => 'alta'])->json('data.id');
        $type = $this->asSystem(fn () => IssueType::where('org_id', $this->org->id)->where('key', 'tarea')->value('id'));
        $this->postJson('/api/proyectos/PCL/incidencias', ['type_id' => $type, 'title' => 'Buscar pagos'])->assertCreated();
        $this->token = $this->ciToken();
    }

    public function test_a_pull_request_scan_opens_its_record_and_a_new_commit_goes_back_to_review(): void
    {
        $sha1 = str_repeat('a', 40);
        $this->ci([$this->fixture('opengrep.sarif'), $this->gitleaksClean()], ['commit' => $sha1, 'branch' => 'main', 'pr' => 42, 'source_branch' => 'feature/PCL-1-buscar'])->assertStatus(202);

        $delivery = $this->asSystem(fn () => Delivery::firstOrFail());
        $this->assertSame("pr:{$this->assetId}:42", $delivery->delivery_key);
        $this->assertSame([$sha1, 'main', 'feature/PCL-1-buscar'], [$delivery->head_sha, $delivery->target_branch, $delivery->source_branch]);
        $this->assertSame('correccion', $delivery->state); // la inyección SQL nueva (alta) hace fallar el control de código
        $this->assertSame('fail', $delivery->gate);

        $show = $this->actingInOrg($this->leader, $this->org)->getJson("/api/proyectos/PCL/entregas/{$delivery->id}")->assertOk();
        $controls = collect($show->json('data.controls'))->keyBy('control');
        $this->assertSame('fail', $controls['escaneo_sast']['result']);
        $this->assertSame('pass', $controls['escaneo_secretos']['result']);
        $this->assertSame('PCL-1', $show->json('data.tasks.0.key')); // vinculada por la rama

        // Commit nuevo, ya corregido: vuelve a la revisión automática y el anterior queda en el historial.
        $clean = json_decode(file_get_contents(base_path('tests/fixtures/security/opengrep.sarif')), true);
        $clean['runs'][0]['results'] = [];
        $sha2 = str_repeat('b', 40);
        $this->ci([UploadedFile::fake()->createWithContent('opengrep.sarif', json_encode($clean)), $this->gitleaksClean()], ['commit' => $sha2, 'branch' => 'main', 'pr' => 42, 'source_branch' => 'feature/PCL-1-buscar'])->assertStatus(202);
        $delivery = $this->asSystem(fn () => $delivery->fresh());
        $this->assertSame($sha2, $delivery->head_sha);
        $this->assertSame(1, $this->asSystem(fn () => Delivery::count())); // un mismo PR, un mismo expediente
        $show = $this->actingInOrg($this->leader, $this->org)->getJson("/api/proyectos/PCL/entregas/{$delivery->id}")->assertOk();
        $this->assertCount(2, $show->json('data.commits'));
        $this->assertSame('pass', collect($show->json('data.controls'))->firstWhere('control', 'escaneo_sast')['result']);
        // Nivel «alto» (activo de criticidad alta): Trivy no llegó (sin datos, bloquea) y faltan protección, revisión y seguridad.
        $this->assertSame('revision_automatica', $delivery->state);
        $this->assertSame('pending', $delivery->gate);
    }

    public function test_the_policy_levels_and_not_applicable_need_the_right_permission(): void
    {
        $this->getJson('/api/proyectos/PCL/entregas/politica')->assertOk()->assertJsonPath('data.risk_level', 'alto')->assertJsonPath('data.gate_enabled', false);
        $this->putJson('/api/proyectos/PCL/entregas/politica', ['gate_enabled' => true, 'risk_level' => 'bajo'])->assertOk();
        $this->ci([$this->gitleaksClean(), $this->opengrepClean()], ['commit' => str_repeat('c', 40), 'branch' => 'main', 'pr' => 7])->assertStatus(202);
        $id = $this->asSystem(fn () => Delivery::value('id'));
        // Nivel bajo: secretos y código pasan; Trivy no es obligatorio. Faltan las pruebas del commit (sin datos, bloquea).
        $delivery = $this->asSystem(fn () => Delivery::find($id));
        $this->assertSame('pending', $delivery->gate);
        $this->assertSame('revision_automatica', $delivery->state);
        $this->assertSame('pass', $this->control($id, 'escaneo_sast')['result']);
        $this->assertFalse($this->control($id, 'escaneo_dependencias')['required']);

        // Un desarrollador no cambia la política ni marca «no aplica».
        $dev = $this->addToProject('dev');
        $this->actingInOrg($dev, $this->org)->putJson('/api/proyectos/PCL/entregas/politica', ['gate_enabled' => false, 'risk_level' => 'bajo'])->assertForbidden();
        $this->postJson("/api/proyectos/PCL/entregas/{$id}/controles/repositorio_protegido", ['result' => 'na', 'reason' => 'Repositorio interno sin plan pago'])->assertForbidden();

        // El líder sí, pero con motivo.
        $this->actingInOrg($this->leader, $this->org)->putJson('/api/proyectos/PCL/entregas/politica', ['gate_enabled' => true, 'risk_level' => 'medio'])->assertOk();
        $this->postJson("/api/proyectos/PCL/entregas/{$id}/controles/repositorio_protegido", ['result' => 'na'])->assertStatus(422);
        $this->postJson("/api/proyectos/PCL/entregas/{$id}/controles/repositorio_protegido", ['result' => 'na', 'reason' => 'corto'])->assertForbidden();
        $this->postJson("/api/proyectos/PCL/entregas/{$id}/controles/repositorio_protegido", ['result' => 'na', 'reason' => 'Repositorio interno, sin plan pago de GitHub'])->assertOk();
        $this->postJson("/api/proyectos/PCL/entregas/{$id}/controles/escaneo_sast", ['result' => 'pass'])->assertForbidden(); // los automáticos no se marcan
    }

    public function test_branch_protection_and_security_validation(): void
    {
        $this->putJson('/api/proyectos/PCL/entregas/politica', ['gate_enabled' => true, 'risk_level' => 'alto'])->assertOk();
        $projectId = $this->asSystem(fn () => Project::where('key', 'PCL')->value('id'));
        $this->asSystem(fn () => Repository::forceCreate(['org_id' => $this->org->id, 'project_id' => $projectId, 'provider' => 'github', 'owner' => 'pcl', 'name' => 'portal', 'default_branch' => 'main', 'hook_token' => str_repeat('a', 40), 'token_encrypted' => 'ghp_token_de_prueba']));
        $status = 404;
        Http::fake(function ($request) use (&$status) {
            return str_contains($request->url(), '/branches/main/protection') ? Http::response($status === 200 ? ['required_pull_request_reviews' => ['required_approving_review_count' => 1], 'required_status_checks' => ['contexts' => ['calidad']]] : ['message' => 'x'], $status) : Http::response([], 404);
        });
        $this->ci([$this->gitleaksClean(), $this->opengrepClean()], ['commit' => str_repeat('d', 40), 'branch' => 'main', 'pr' => 9])->assertStatus(202);
        $id = $this->asSystem(fn () => Delivery::value('id'));
        $this->assertSame('fail', $this->control($id, 'repositorio_protegido')['result']);

        $status = 403;
        $this->postJson("/api/proyectos/PCL/entregas/{$id}/evaluar")->assertOk();
        $this->assertStringContainsString('Administration: read', $this->control($id, 'repositorio_protegido')['detail']);

        $status = 200;
        $this->postJson("/api/proyectos/PCL/entregas/{$id}/evaluar")->assertOk();
        $this->assertSame('pass', $this->control($id, 'repositorio_protegido')['result']);

        // Validación de seguridad: el rol Seguridad sí; un desarrollador no.
        $dev = $this->addToProject('dev');
        $this->actingInOrg($dev, $this->org)->postJson("/api/proyectos/PCL/entregas/{$id}/controles/validacion_seguridad", ['result' => 'pass'])->assertForbidden();
        $sec = $this->addToProject('seguridad');
        $this->actingInOrg($sec, $this->org)->postJson("/api/proyectos/PCL/entregas/{$id}/controles/validacion_seguridad", ['result' => 'pass'])->assertOk();
        $this->assertSame('pass', $this->control($id, 'validacion_seguridad')['result']);
    }

    public function test_the_ci_gate_and_a_merge_without_approval(): void
    {
        $sha = str_repeat('e', 40);
        // Compuerta apagada: el paso del CI pasa.
        $this->ciGet("/api/v1/compuerta?commit={$sha}&pr=5")->assertOk()->assertJsonPath('data.result', 'pass')->assertJsonPath('data.gate_enabled', false);
        $this->putJson('/api/proyectos/PCL/entregas/politica', ['gate_enabled' => true, 'risk_level' => 'medio'])->assertOk();
        $this->ciGet("/api/v1/compuerta?commit={$sha}&pr=5")->assertOk()->assertJsonPath('data.result', 'pending');
        $this->ci([$this->fixture('opengrep.sarif'), $this->gitleaksClean()], ['commit' => $sha, 'branch' => 'main', 'pr' => 5])->assertStatus(202);
        $this->ciGet("/api/v1/compuerta?commit={$sha}&pr=5")->assertOk()->assertJsonPath('data.result', 'fail');

        // GitHub avisa que el PR se fusionó sin aprobación en GestivaPro: queda marcado y se avisa al líder.
        $projectId = $this->asSystem(fn () => Project::where('key', 'PCL')->value('id'));
        app(OrgContext::class)->runForOrg($this->org->id, function () use ($projectId, $sha): void {
            $repo = Repository::forceCreate(['org_id' => $this->org->id, 'project_id' => $projectId, 'provider' => 'github', 'owner' => 'pcl', 'name' => 'portal', 'default_branch' => 'main', 'hook_token' => str_repeat('a', 40)]);
            $pr = RepoPullRequest::forceCreate(['org_id' => $this->org->id, 'repository_id' => $repo->id, 'number' => 5, 'title' => 'PCL-1 buscar pagos', 'author_login' => 'ana', 'state' => 'fusionado', 'head_branch' => 'feature/x', 'head_sha' => $sha, 'merged_at' => now(), 'additions' => 1, 'deletions' => 0]);
            app(Deliveries::class)->fromPullRequest($repo, $pr, 'main', ['ana']);
        });
        $delivery = $this->asSystem(fn () => Delivery::firstOrFail());
        $this->assertSame('fusionado', $delivery->state);
        $this->assertTrue($delivery->merged_without_approval);
        $this->assertTrue($this->asSystem(fn () => Notice::where('user_id', $this->leader->id)->where('title', 'like', '%sin aprobación%')->exists()));
        $this->actingInOrg($this->leader, $this->org)->getJson('/api/expedientes?sin_aprobacion=1')->assertOk()->assertJsonPath('data.deliveries.0.merged_without_approval', true);
    }

    public function test_another_organization_or_project_sees_nothing(): void
    {
        $this->ci([$this->gitleaksClean(), $this->opengrepClean()], ['commit' => str_repeat('f', 40), 'branch' => 'main', 'pr' => 3])->assertStatus(202);
        $id = $this->asSystem(fn () => Delivery::value('id'));

        $other = $this->makeOrg('andina');
        $outsider = $this->makeMember($other, 'lider_proyectos');
        $this->actingInOrg($outsider, $other)->getJson("/api/proyectos/PCL/entregas/{$id}")->assertNotFound();
        $this->getJson('/api/expedientes')->assertOk()->assertJsonCount(0, 'data.deliveries');

        // Alguien de la organización que no está en el proyecto (privado) tampoco.
        $stranger = $this->makeMember($this->org, 'usuario');
        $this->actingInOrg($stranger, $this->org)->getJson("/api/proyectos/PCL/entregas/{$id}")->assertNotFound();
        $this->getJson('/api/expedientes')->assertOk()->assertJsonCount(0, 'data.deliveries');

        // El cliente del proyecto no ve el código ni los expedientes.
        $client = $this->addToProject('cliente');
        $this->actingInOrg($client, $this->org)->getJson('/api/proyectos/PCL/entregas')->assertForbidden();
    }

    // ---------- Ayudas ----------

    private function control(int $id, string $control): array
    {
        return collect($this->actingInOrg($this->leader, $this->org)->getJson("/api/proyectos/PCL/entregas/{$id}")->json('data.controls'))->firstWhere('control', $control);
    }

    private function ciToken(): string
    {
        $plain = 'tfc_'.bin2hex(random_bytes(20));
        $this->asSystem(fn () => CiToken::forceCreate(['org_id' => $this->org->id, 'project_id' => Project::where('org_id', $this->org->id)->where('key', 'PCL')->value('id'), 'name' => 'CI', 'prefix' => substr($plain, 0, 8), 'token_hash' => hash('sha256', $plain), 'expires_at' => now()->addYear()]));

        return $plain;
    }

    private function ci(array $files, array $extra = [])
    {
        $saved = $this->defaultHeaders;
        $this->flushSession();
        app('auth')->forgetGuards();
        $response = $this->withHeaders(['Authorization' => "Bearer {$this->token}", 'Accept' => 'application/json', 'Origin' => '', 'Referer' => ''])->post('/api/v1/escaneos', $extra + ['files' => $files]);
        $this->defaultHeaders = $saved;
        $this->actingInOrg($this->leader, $this->org);

        return $response;
    }

    private function ciGet(string $url)
    {
        $saved = $this->defaultHeaders;
        $this->flushSession();
        app('auth')->forgetGuards();
        $response = $this->withHeaders(['Authorization' => "Bearer {$this->token}", 'Origin' => '', 'Referer' => ''])->getJson($url);
        $this->defaultHeaders = $saved;
        $this->actingInOrg($this->leader, $this->org);

        return $response;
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

        return $user;
    }

    private function fixture(string $name): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, file_get_contents(base_path("tests/fixtures/security/{$name}")));
    }

    private function gitleaksClean(): UploadedFile
    {
        $sarif = json_decode(file_get_contents(base_path('tests/fixtures/security/gitleaks.sarif')), true);
        $sarif['runs'][0]['results'] = [];

        return UploadedFile::fake()->createWithContent('gitleaks.sarif', json_encode($sarif));
    }

    private function opengrepClean(): UploadedFile
    {
        $sarif = json_decode(file_get_contents(base_path('tests/fixtures/security/opengrep.sarif')), true);
        $sarif['runs'][0]['results'] = [];

        return UploadedFile::fake()->createWithContent('opengrep.sarif', json_encode($sarif));
    }
}

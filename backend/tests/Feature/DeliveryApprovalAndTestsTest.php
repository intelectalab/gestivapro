<?php

namespace Tests\Feature;

use App\Models\AcceptanceCriterion;
use App\Models\AuditLog;
use App\Models\CiToken;
use App\Models\Delivery;
use App\Models\DeliveryApproval;
use App\Models\DeliveryCheck;
use App\Models\GateException;
use App\Models\Issue;
use App\Models\IssueType;
use App\Models\Organization;
use App\Models\Project;
use App\Models\Role;
use App\Models\TestResult;
use App\Models\User;
use App\Models\Version;
use App\Support\Auth\MfaService;
use App\Support\Auth\Totp;
use App\Support\Delivery\GateExceptions;
use App\Support\Tenancy\OrgContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * S29 · Entregas II y pruebas: resultados JUnit (PRU-01), criterios con número y cobertura (PRU-02), aprobación
 * independiente con segundo factor (ENT-03), excepciones con vencimiento y la puerta al liberar (ENT-04).
 */
class DeliveryApprovalAndTestsTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    private User $leader;

    private User $admin;

    private string $token;

    private string $secret;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Storage::fake('local');
        $this->org = $this->makeOrg('gsc', 'GSC', 'interna');
        $this->admin = $this->withMfa($this->makeMember($this->org, 'admin'));
        $this->leader = $this->makeMember($this->org, 'lider_proyectos');
        $this->actingInOrg($this->leader, $this->org)->postJson('/api/proyectos', ['name' => 'Portal', 'key' => 'PCL', 'template' => 'scrum', 'lifecycle' => 'agil', 'visibility' => 'privado'])->assertCreated();
        $this->postJson('/api/proyectos/PCL/seguridad/activos', ['kind' => 'repo', 'ref' => 'https://github.com/pcl/portal', 'branch' => 'main', 'criticality' => 'baja'])->assertCreated();
        $type = $this->asSystem(fn () => IssueType::where('org_id', $this->org->id)->where('key', 'tarea')->value('id'));
        $this->postJson('/api/proyectos/PCL/incidencias', ['type_id' => $type, 'title' => 'Buscar pagos', 'acceptance_criteria' => [['text' => 'El cliente ve sus pagos'], ['text' => 'Otra empresa no los ve']]])->assertCreated();
        $this->putJson('/api/proyectos/PCL/entregas/politica', ['gate_enabled' => true, 'risk_level' => 'bajo'])->assertOk();
        $this->token = $this->ciToken();
    }

    public function test_junit_results_retries_classification_and_safe_parsing(): void
    {
        $sha = str_repeat('a', 40);
        $xml = '<?xml version="1.0"?><testsuites><testsuite name="api">'
            .'<testcase classname="PagosTest" name="lista" time="0.12"/>'
            .'<testcase classname="PagosTest" name="filtra"><failure message="esperaba 2, llegó 3 para ana@empresa.pe tarjeta 4111111111111111">trace</failure></testcase>'
            .'<testcase classname="PagosTest" name="lento"><failure message="timeout"/></testcase><testcase classname="PagosTest" name="lento"/>'
            .'</testsuite></testsuites>';
        $res = $this->ciTests($xml, ['commit' => $sha, 'pr' => 4, 'branch' => 'main', 'source_branch' => 'feature/PCL-1-pagos', 'suite' => 'api'])->assertStatus(202);
        $this->assertSame(['pass' => 2, 'fail' => 1, 'error' => 0, 'skipped' => 0, 'retried' => 1], $res->json('data.totals'));
        $failed = $this->asSystem(fn () => TestResult::where('status', 'fail')->first());
        $this->assertStringNotContainsString('ana@empresa.pe', $failed->message);
        $this->assertStringNotContainsString('4111111111111111', $failed->message);
        $this->assertTrue($this->asSystem(fn () => TestResult::where('name', 'PagosTest::lento')->value('retried_pass')));

        $delivery = $this->asSystem(fn () => Delivery::firstOrFail());
        $this->assertSame('fail', $this->control($delivery->id, 'pruebas')['result']);

        // QA marca el fallo como inestable: deja de bloquear (pero no se borra).
        $qa = $this->addToProject('qa');
        $this->actingInOrg($qa, $this->org)->postJson("/api/proyectos/PCL/pruebas/resultados/{$failed->id}/clasificar", ['classification' => 'inestable'])->assertOk();
        $this->postJson("/api/proyectos/PCL/entregas/{$delivery->id}/evaluar")->assertOk();
        $this->assertSame('pass', $this->control($delivery->id, 'pruebas')['result']);
        $dev = $this->addToProject('dev');
        $this->actingInOrg($dev, $this->org)->postJson("/api/proyectos/PCL/pruebas/resultados/{$failed->id}/clasificar", ['classification' => 'producto'])->assertForbidden();

        // Un JUnit con entidades externas (XXE) se rechaza.
        $this->ciTests('<?xml version="1.0"?><!DOCTYPE x [<!ENTITY e SYSTEM "file:///etc/passwd">]><testsuite><testcase name="&e;"/></testsuite>', ['commit' => $sha])->assertStatus(422);
    }

    public function test_criteria_have_numbers_and_coverage_counts_cases_or_manual_justification(): void
    {
        $issue = $this->asSystem(fn () => Issue::firstOrFail());
        $criteria = $this->asSystem(fn () => AcceptanceCriterion::where('issue_id', $issue->id)->orderBy('position')->get());
        $this->assertCount(2, $criteria);
        $this->assertSame($criteria->pluck('id')->all(), collect($issue->acceptance_criteria)->pluck('cid')->all()); // la lista guarda su número

        // Marcar una casilla no cambia los números.
        $items = $issue->acceptance_criteria;
        $items[0]['done'] = true;
        $this->patchJson("/api/proyectos/PCL/incidencias/{$issue->number}", ['acceptance_criteria' => $items])->assertOk();
        $this->assertSame($criteria->pluck('id')->all(), $this->asSystem(fn () => AcceptanceCriterion::where('issue_id', $issue->id)->orderBy('position')->pluck('id')->all()));

        $qa = $this->addToProject('qa');
        $this->actingInOrg($qa, $this->org)->postJson('/api/proyectos/PCL/pruebas/casos', ['issue_number' => $issue->number, 'criterion_id' => $criteria[0]->id, 'title' => 'Lista de pagos', 'kind' => 'automatica', 'match_name' => 'PagosTest::lista'])->assertCreated();
        $sha = str_repeat('b', 40);
        $this->ciTests('<testsuite><testcase classname="PagosTest" name="lista"/></testsuite>', ['commit' => $sha, 'pr' => 6, 'source_branch' => 'feature/PCL-1-x'])->assertStatus(202);
        $id = $this->asSystem(fn () => Delivery::value('id'));
        $coverage = $this->control($id, 'cobertura_criterios');
        $this->assertSame('pending', $coverage['result']);
        $this->assertSame(50, $coverage['evidence']['percent']);

        // El segundo criterio, verificado a mano con su justificación (plantilla S14: dos empresas).
        $this->actingInOrg($qa, $this->org)->postJson("/api/proyectos/PCL/criterios/{$criteria[1]->id}/manual", ['note' => 'Verificado por Rosa con dos cuentas de prueba en dos organizaciones cambiando el id en la petición; captura en el expediente.'])->assertOk();
        $this->postJson("/api/proyectos/PCL/entregas/{$id}/evaluar")->assertOk();
        $this->assertSame('pass', $this->control($id, 'cobertura_criterios')['result']);
    }

    public function test_independent_approval_with_second_factor_and_a_new_commit_revokes_it(): void
    {
        $id = $this->readyForApproval(str_repeat('c', 40), ['ana']);

        // Sin cuenta de GitHub confirmada, no aprueba.
        $this->actingInOrg($this->leader, $this->org)->postJson("/api/proyectos/PCL/entregas/{$id}/decision", ['decision' => 'aprobado', 'code' => '000000'])->assertStatus(422)->assertJsonPath('errors.decision.0', fn ($m) => str_contains($m, 'confirmada'));
        // El autor no aprueba su propio cambio.
        $this->setGithub($this->leader, 'ana');
        $this->postJson("/api/proyectos/PCL/entregas/{$id}/decision", ['decision' => 'aprobado', 'code' => '000000'])->assertStatus(422)->assertJsonPath('errors.decision.0', fn ($m) => str_contains($m, 'autor'));
        // Con su cuenta, segundo factor y código correcto, sí.
        $this->setGithub($this->leader, 'carla-gsc');
        $this->leader = $this->withMfa($this->leader);
        $this->actingInOrg($this->leader, $this->org)->postJson("/api/proyectos/PCL/entregas/{$id}/decision", ['decision' => 'aprobado', 'code' => '123456'])->assertStatus(422)->assertJsonPath('errors.code.0', fn ($m) => str_contains($m, 'no es correcto'));
        $this->postJson("/api/proyectos/PCL/entregas/{$id}/decision", ['decision' => 'aprobado', 'code' => $this->code($this->leader)])->assertOk();
        $delivery = $this->asSystem(fn () => Delivery::find($id));
        $this->assertSame('aprobado', $delivery->state);
        $this->assertSame('pass', $delivery->gate);
        $this->assertNotNull($this->asSystem(fn () => DeliveryApproval::where('delivery_id', $id)->value('evidence_hash')));
        $this->ciGet('/api/v1/compuerta?commit='.str_repeat('c', 40).'&pr=8')->assertJsonPath('data.result', 'pass');

        // Llega un commit nuevo: la aprobación se anula y vuelve a revisión.
        $this->readyForApproval(str_repeat('d', 40), ['ana']);
        $this->assertSame('commit_nuevo', $this->asSystem(fn () => DeliveryApproval::where('delivery_id', $id)->value('revoked_reason')));
        $this->assertSame('aprobacion', $this->asSystem(fn () => Delivery::find($id))->state);
        $this->ciGet('/api/v1/compuerta?commit='.str_repeat('d', 40).'&pr=8')->assertJsonPath('data.result', 'pending');

        // Un desarrollador no aprueba.
        $dev = $this->addToProject('dev');
        $this->actingInOrg($dev, $this->org)->postJson("/api/proyectos/PCL/entregas/{$id}/decision", ['decision' => 'aprobado', 'code' => '000000'])->assertForbidden();
    }

    public function test_exceptions_expire_and_critical_ones_need_their_permission(): void
    {
        $sha = str_repeat('e', 40);
        $this->ciScan([$this->fixture('opengrep.sarif'), $this->gitleaksClean()], ['commit' => $sha, 'branch' => 'main', 'pr' => 11, 'source_branch' => 'feature/PCL-1-z']);
        $id = $this->asSystem(fn () => Delivery::value('id'));
        $this->assertSame('fail', $this->control($id, 'escaneo_sast')['result']);
        $owner = $this->addToProject('dev');
        $body = fn (string $control) => ['control' => $control, 'reason' => 'Se corrige en el próximo sprint, el riesgo está contenido por el WAF', 'owner_id' => $owner->id, 'residual_risk' => 'medio', 'days' => 30];

        // Un secreto expuesto nunca tiene excepción.
        $this->actingInOrg($this->leader, $this->org)->postJson("/api/proyectos/PCL/entregas/{$id}/excepciones", $body('escaneo_secretos'))->assertStatus(422);
        // Normal: el líder la da; el control pasa a «excepción».
        $this->postJson("/api/proyectos/PCL/entregas/{$id}/excepciones", $body('escaneo_sast'))->assertCreated();
        $this->assertSame('exception', $this->control($id, 'escaneo_sast')['result']);
        // Máximo 90 días.
        $this->postJson("/api/proyectos/PCL/entregas/{$id}/excepciones", ['days' => 120] + $body('escaneo_dependencias'))->assertStatus(422);

        // Nivel crítico: el líder ya no puede; el Director técnico sí.
        $this->putJson('/api/proyectos/PCL/entregas/politica', ['gate_enabled' => true, 'risk_level' => 'critico'])->assertOk();
        $this->postJson("/api/proyectos/PCL/entregas/{$id}/excepciones", $body('repositorio_protegido'))->assertStatus(422)->assertJsonPath('errors.control.0', fn ($m) => str_contains($m, 'críticas'));
        $director = $this->makeMember($this->org, 'director_tecnico');
        $this->actingInOrg($director, $this->org)->postJson("/api/proyectos/PCL/entregas/{$id}/excepciones", $body('repositorio_protegido'))->assertCreated();

        // Al vencer: vuelve a bloquear y deja una incidencia para el responsable.
        $this->travel(31)->days();
        app(GateExceptions::class)->expire();
        $expired = $this->asSystem(fn () => GateException::where('control', 'escaneo_sast')->first());
        $this->assertSame('vencida', $expired->status);
        $this->assertSame($owner->id, $this->asSystem(fn () => Issue::find($expired->issue_id))->assignee_id);
        $this->assertSame('fail', $this->control($id, 'escaneo_sast')['result']);
    }

    public function test_manual_qa_and_the_release_gate(): void
    {
        $issue = $this->asSystem(fn () => Issue::firstOrFail());
        $qa = $this->addToProject('qa');
        $case = $this->actingInOrg($qa, $this->org)->postJson('/api/proyectos/PCL/pruebas/casos', ['issue_number' => $issue->number, 'title' => 'Ver pagos en el celular', 'kind' => 'manual', 'steps' => '1. Entrar 2. Ver pagos', 'expected' => 'Se ven los pagos'])->json('data.id');
        $this->putJson('/api/proyectos/PCL/entregas/politica', ['gate_enabled' => true, 'risk_level' => 'medio'])->assertForbidden(); // QA no cambia la política
        $id = $this->readyForApproval(str_repeat('f', 40), ['ana']);

        // QA registra el caso manual con evidencia.
        $this->actingInOrg($qa, $this->org)->post("/api/proyectos/PCL/entregas/{$id}/manual", ['case_id' => $case, 'result' => 'pass', 'environment' => 'QA', 'file' => UploadedFile::fake()->createWithContent('captura.png', 'png')], ['Accept' => 'application/json'])->assertCreated();
        $this->actingInOrg($this->leader, $this->org)->putJson('/api/proyectos/PCL/entregas/politica', ['gate_enabled' => true, 'risk_level' => 'medio'])->assertOk();
        $this->postJson("/api/proyectos/PCL/entregas/{$id}/evaluar")->assertOk();
        $this->assertSame('pass', $this->control($id, 'qa_funcional')['result']);

        // Liberar la versión con un expediente sin fusionar y sin F3/F4: no se puede.
        $versionId = $this->postJson('/api/proyectos/PCL/versiones', ['name' => '2.0'])->assertCreated()->json('data.id');
        $this->patchJson("/api/proyectos/PCL/incidencias/{$issue->number}", ['version_id' => $versionId])->assertOk();
        $res = $this->patchJson("/api/proyectos/PCL/versiones/{$versionId}", ['status' => 'liberada'])->assertStatus(422);
        $this->assertStringContainsString('no está fusionado', $res->json('message'));
        $this->assertStringContainsString('F3', $res->json('message'));

        // Fusionado con aprobación y F3/F4 marcados: se libera y queda el expediente de liberación.
        app(OrgContext::class)->runForOrg($this->org->id, function () use ($id, $versionId): void {
            Delivery::whereKey($id)->update(['state' => 'fusionado', 'merged_without_approval' => false]);
            foreach (['F3', 'F4'] as $code) {
                DeliveryCheck::forceCreate(['org_id' => $this->org->id, 'project_id' => Project::where('key', 'PCL')->value('id'), 'version_id' => $versionId, 'code' => $code, 'result' => 'cumple', 'evidence' => 'Probado', 'checked_by' => $this->leader->id, 'checked_at' => now()]);
            }
        });
        $this->patchJson("/api/proyectos/PCL/versiones/{$versionId}", ['status' => 'liberada'])->assertOk();
        $this->assertSame('liberado', $this->asSystem(fn () => Delivery::find($id))->state);
        $this->assertSame('liberada', $this->asSystem(fn () => Version::find($versionId))->status);
        $this->assertTrue($this->asSystem(fn () => AuditLog::where('action', 'delivery.release')->exists()));
    }

    // ---------- Ayudas ----------

    /** Escaneo limpio y JUnit que pasa: queda esperando la aprobación (nivel bajo). */
    private function readyForApproval(string $sha, array $authors): int
    {
        $this->ciScan([$this->gitleaksClean(), $this->opengrepClean()], ['commit' => $sha, 'branch' => 'main', 'pr' => 8, 'source_branch' => 'feature/PCL-1-pagos']);
        $this->ciTests('<testsuite><testcase classname="A" name="b"/></testsuite>', ['commit' => $sha, 'pr' => 8, 'source_branch' => 'feature/PCL-1-pagos'])->assertStatus(202);
        $id = $this->asSystem(fn () => Delivery::value('id'));
        $this->asSystem(fn () => Delivery::whereKey($id)->update(['author_logins' => json_encode($authors)]));
        $this->actingInOrg($this->leader, $this->org)->postJson("/api/proyectos/PCL/entregas/{$id}/evaluar")->assertOk();
        $this->assertSame('aprobacion', $this->asSystem(fn () => Delivery::find($id))->state);

        return $id;
    }

    private function setGithub(User $user, string $login): void
    {
        $this->actingInOrg($this->admin, $this->org)->putJson("/api/personas/{$user->id}/github", ['github_login' => $login])->assertOk();
        $this->actingInOrg($this->leader, $this->org);
    }

    private function control(int $id, string $control): array
    {
        return collect($this->actingInOrg($this->leader, $this->org)->getJson("/api/proyectos/PCL/entregas/{$id}")->json('data.controls'))->firstWhere('control', $control);
    }

    private function withMfa(User $user): User
    {
        $mfa = app(MfaService::class);
        $this->secret = $mfa->start($user);
        $mfa->enable($user, Totp::code($this->secret, intdiv(time(), 30)));

        return $user->fresh();
    }

    private function code(User $user): string
    {
        return Totp::code($this->secret, intdiv(time(), 30) + 1);
    }

    private function ciToken(): string
    {
        $plain = 'tfc_'.bin2hex(random_bytes(20));
        $this->asSystem(fn () => CiToken::forceCreate(['org_id' => $this->org->id, 'project_id' => Project::where('org_id', $this->org->id)->where('key', 'PCL')->value('id'), 'name' => 'CI', 'prefix' => substr($plain, 0, 8), 'token_hash' => hash('sha256', $plain), 'expires_at' => now()->addYear()]));

        return $plain;
    }

    private function asCi(callable $call)
    {
        $saved = $this->defaultHeaders;
        $this->flushSession();
        app('auth')->forgetGuards();
        $this->withHeaders(['Authorization' => "Bearer {$this->token}", 'Accept' => 'application/json', 'Origin' => '', 'Referer' => '']);
        $response = $call();
        $this->defaultHeaders = $saved;
        $this->actingInOrg($this->leader, $this->org);

        return $response;
    }

    private function ciScan(array $files, array $extra)
    {
        return $this->asCi(fn () => $this->post('/api/v1/escaneos', $extra + ['files' => $files]))->assertStatus(202);
    }

    private function ciTests(string $xml, array $extra)
    {
        return $this->asCi(fn () => $this->post('/api/v1/pruebas', $extra + ['file' => UploadedFile::fake()->createWithContent('junit.xml', $xml)]));
    }

    private function ciGet(string $url)
    {
        return $this->asCi(fn () => $this->getJson($url));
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

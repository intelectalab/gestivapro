<?php

namespace Tests\Feature;

use App\Jobs\CreateIssueBranch;
use App\Jobs\SyncRepository;
use App\Models\Activity;
use App\Models\AuditLog;
use App\Models\Deployment;
use App\Models\Environment;
use App\Models\Issue;
use App\Models\IssueCodeLink;
use App\Models\IssueType;
use App\Models\Organization;
use App\Models\OrgSetting;
use App\Models\Repository;
use App\Models\Role;
use App\Models\User;
use App\Models\UserMfa;
use App\Models\Version;
use App\Models\Webhook;
use App\Models\WorkflowState;
use App\Support\Auth\Totp;
use App\Support\Code\RepoSync;
use App\Support\Delivery\DeploymentRegistry;
use App\Support\Lifecycle\LifecycleSummaryCache;
use App\Support\Network\PublicAddress;
use App\Support\Tenancy\OrgContext;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * S3 · Código y ciclo de vida: separación entre organizaciones y por rol, token de GitHub protegido,
 * sincronización simulada con vínculos y automatismos que respetan el flujo, despliegues firmados con
 * segundo factor para Producción, puertas del ciclo, versiones, requisitos y webhooks contra SSRF.
 */
class CodeAndLifecycleTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = 'github_pat_PRUEBA1234567890abcdefXYZ9';

    private Organization $org;

    private User $leader;

    /** Lo que responde el GitHub simulado (se cambia dentro de cada prueba). */
    private array $gh = ['pulls' => [], 'pull' => [], 'commits' => [], 'runs' => [], 'releases' => [], 'status' => 200];

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        PublicAddress::resolveUsing(fn (string $host) => str_ends_with($host, '.interno') ? ['10.0.0.5'] : ['93.184.216.34']);
        $this->fakeGitHub();
        $this->org = $this->makeOrg('gsc', 'GSC', 'interna');
        $this->leader = $this->makeMember($this->org, 'lider_proyectos');
        $this->actingInOrg($this->leader, $this->org)->postJson('/api/proyectos', ['name' => 'Portal', 'key' => 'PCL', 'template' => 'scrum', 'lifecycle' => 'agil', 'visibility' => 'privado'])->assertCreated();
    }

    protected function tearDown(): void
    {
        PublicAddress::resolveUsing(null);
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ---------- Separación y permisos ----------

    public function test_a_project_starts_with_environments_and_lifecycle_phases(): void
    {
        $this->getJson('/api/proyectos/PCL/entornos')->assertOk()->assertJsonCount(3, 'data.environments')->assertJsonPath('data.environments.2.kind', 'produccion');
        $this->getJson('/api/proyectos/PCL/ciclo')->assertOk()->assertJsonPath('data.current.name', 'Descubrimiento y requisitos')->assertJsonCount(5, 'data.phases');
    }

    public function test_the_lifecycle_overview_reads_the_person_permissions_once_for_all_projects(): void
    {
        foreach (['CRM', 'ERP', 'APP'] as $key) {
            $this->postJson('/api/proyectos', ['name' => "Proyecto {$key}", 'key' => $key, 'template' => 'kanban', 'lifecycle' => 'agil', 'visibility' => 'privado'])->assertCreated();
        }

        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->getJson('/api/ciclo-de-vida')->assertOk()->assertJsonCount(4, 'data')->assertJsonPath('data.0.phase', 'Descubrimiento y requisitos');
        $memberships = collect(DB::getQueryLog())->filter(fn ($q) => str_contains($q['query'], 'from "memberships"'))->count();
        DB::disableQueryLog();

        // Antes se leía la membresía (y su rol y permisos) unas tres veces por proyecto: 12 con 4 proyectos.
        // Ahora, una vez en la pantalla y las de los filtros de entrada del pedido.
        $this->assertLessThanOrEqual(3, $memberships);
    }

    /** S36 · D-36-4: el resumen de cada proyecto se guarda 5 minutos y se recalcula apenas cambia algo del proyecto. */
    public function test_the_lifecycle_overview_keeps_each_summary_until_the_project_changes(): void
    {
        $phaseReads = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->getJson('/api/ciclo-de-vida')->assertOk()->assertJsonPath('data.0.key', 'PCL');
            $n = collect(DB::getQueryLog())->filter(fn ($q) => str_contains($q['query'], 'from "lifecycle_phases"'))->count();
            DB::disableQueryLog();

            return $n;
        };

        $this->assertGreaterThan(0, $phaseReads());
        $this->assertSame(0, $phaseReads()); // guardado: no recalcula

        // Un cambio del proyecto (una versión nueva) borra su resumen.
        $this->postJson('/api/proyectos/PCL/versiones', ['name' => '1.0'])->assertCreated();
        $this->assertGreaterThan(0, $phaseReads());
        $this->assertSame(0, $phaseReads());

        // Un cambio en los ajustes de la organización vale para todos sus proyectos.
        $this->asSystem(fn () => (new OrgSetting)->forceFill(['org_id' => $this->org->id, 'key' => 'delivery', 'value' => ['require_threat_model' => true]])->save());
        $this->assertGreaterThan(0, $phaseReads());

        // Lo que cambia solo con el tiempo: a los 5 minutos se vuelve a calcular.
        $this->assertSame(0, $phaseReads());
        Carbon::setTestNow(now()->addSeconds(LifecycleSummaryCache::TTL_SECONDS + 1));
        $this->assertGreaterThan(0, $phaseReads());

        // Lo guardado de un proyecto no se muestra a quien no lo ve.
        $client = $this->addToProject('cliente');
        $this->actingInOrg($client, $this->org)->getJson('/api/ciclo-de-vida')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_another_organization_cannot_reach_code_versions_or_deployments(): void
    {
        $this->connect();
        $this->postJson('/api/proyectos/PCL/versiones', ['name' => '1.0'])->assertCreated();
        $other = $this->makeOrg('andina');
        $outsider = $this->makeMember($other, 'admin');

        foreach (['codigo', 'codigo/commits', 'codigo/conexion', 'versiones', 'entornos', 'ciclo', 'ciclo/trazabilidad', 'integraciones'] as $path) {
            $this->actingInOrg($outsider, $other)->getJson("/api/proyectos/PCL/{$path}")->assertNotFound();
        }
        $this->postJson('/api/proyectos/PCL/despliegues', ['environment_id' => 1, 'version_label' => '1.0'])->assertNotFound();

        // La base tampoco deja leer lo de otra organización aunque el código olvide filtrar.
        app(OrgContext::class)->setOrg($other->id);
        $this->assertSame([], DB::select('select id from repositories'));
        $this->assertSame([], DB::select('select id from versions'));
        $this->assertSame([], DB::select('select id from deployments'));
        $this->assertSame([], DB::select('select id from lifecycle_phases'));
    }

    public function test_clients_see_versions_and_environments_but_not_the_code(): void
    {
        $this->connect();
        $client = $this->addToProject('cliente');

        $this->actingInOrg($client, $this->org)->getJson('/api/proyectos/PCL/versiones')->assertOk();
        $this->getJson('/api/proyectos/PCL/entornos')->assertOk()->assertJsonPath('data.can.deploy', false);
        foreach (['codigo', 'codigo/commits', 'codigo/pr', 'codigo/ci', 'ciclo', 'ciclo/trazabilidad', 'ciclo/bitacora'] as $path) {
            $this->getJson("/api/proyectos/PCL/{$path}")->assertForbidden();
        }
        $this->getJson('/api/proyectos/PCL/codigo/conexion')->assertForbidden();
        $this->postJson('/api/proyectos/PCL/versiones', ['name' => '9.9'])->assertForbidden();
        $this->getJson('/api/ciclo-de-vida')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_the_token_is_stored_encrypted_and_never_returned(): void
    {
        $this->connect();
        $response = $this->getJson('/api/proyectos/PCL/codigo/conexion')->assertOk()->assertJsonPath('data.repository.token_hint', 'XYZ9');

        $this->assertStringNotContainsString(self::TOKEN, $response->getContent());
        $raw = DB::table('repositories')->value('token_encrypted');
        $this->assertNotSame(self::TOKEN, $raw);
        $this->assertStringNotContainsString('PRUEBA', (string) $raw);
        $this->assertStringNotContainsString(self::TOKEN, json_encode($this->asSystem(fn () => AuditLog::all()->toArray())));
    }

    public function test_a_bad_token_is_rejected_and_nothing_is_saved(): void
    {
        $this->gh['status'] = 401;
        $this->putJson('/api/proyectos/PCL/codigo/conexion', ['repository' => 'gsc/portal', 'token' => self::TOKEN])->assertStatus(422)->assertJsonPath('errors.token.0', 'GitHub no aceptó el token: puede que haya vencido o que lo hayan revocado.');
        $this->assertSame(0, $this->asSystem(fn () => Repository::count()));
    }

    public function test_only_managers_connect_the_repository(): void
    {
        $dev = $this->addToProject('dev');
        $this->actingInOrg($dev, $this->org)->putJson('/api/proyectos/PCL/codigo/conexion', ['repository' => 'gsc/portal', 'token' => self::TOKEN])->assertForbidden();
        $this->getJson('/api/proyectos/PCL/codigo')->assertOk();
    }

    public function test_ids_from_another_project_are_not_accepted(): void
    {
        $this->postJson('/api/proyectos', ['name' => 'Otro', 'key' => 'OTRO', 'template' => 'kanban', 'lifecycle' => 'agil', 'visibility' => 'privado'])->assertCreated();
        $foreignGate = $this->getJson('/api/proyectos/OTRO/ciclo')->json('data.phases.0.gates.0.id');
        $foreignEnv = $this->asSystem(fn () => Environment::whereHas('project', fn ($q) => $q->where('key', 'OTRO'))->where('kind', 'staging')->value('id'));
        $this->postJson('/api/proyectos/OTRO/despliegues', ['environment_id' => $foreignEnv, 'version_label' => '1.0'])->assertCreated();
        $foreignDeploy = $this->asSystem(fn () => Deployment::value('id'));

        $this->postJson("/api/proyectos/PCL/ciclo/puertas/{$foreignGate}")->assertNotFound();
        $this->postJson('/api/proyectos/PCL/despliegues', ['environment_id' => $foreignEnv, 'version_label' => '1.0'])->assertStatus(422);
        $this->patchJson("/api/proyectos/PCL/despliegues/{$foreignDeploy}", ['status' => 'fallido'])->assertNotFound();
        $this->deleteJson("/api/proyectos/PCL/entornos/{$foreignEnv}")->assertNotFound();
        $this->assertSame('correcto', $this->asSystem(fn () => Deployment::find($foreignDeploy)->status));
    }

    // ---------- Sincronización ----------

    public function test_sync_reads_commits_links_issues_and_moves_them_respecting_the_workflow(): void
    {
        $t0 = Carbon::parse('2026-11-01 10:00:00');
        Carbon::setTestNow($t0);
        $this->issue('Arreglar el ingreso'); // PCL-1
        $review = $this->state('Revisión de código');
        $done = $this->state('Hecho');
        $this->connect(['pr_open_state_id' => $review, 'pr_merged_state_id' => $done]);

        // Un PR abierto después de conectar mueve la incidencia a «Revisión de código».
        Carbon::setTestNow($t0->copy()->addMinutes(10));
        $this->gh['commits'] = [$this->ghCommit('PCL-1 valida la contraseña', $t0->copy()->addMinutes(2))];
        $this->gh['pulls'] = [['number' => 5, 'updated_at' => $t0->copy()->addMinutes(5)->toIso8601String()]];
        $this->gh['pull'] = $this->ghPull(5, 'PCL-1 ingreso seguro', 'open', $t0->copy()->addMinutes(5), null, 30, 5);
        $this->postJson('/api/proyectos/PCL/codigo/sincronizar')->assertOk();

        $this->assertSame($review, $this->issueModel(1)->status_id);
        $show = $this->getJson('/api/proyectos/PCL/incidencias/1')->assertOk();
        $this->assertSame(5, $show->json('data.code.pull_requests.0.number'));
        $this->assertSame('PCL-1 valida la contraseña', $show->json('data.code.commits.0.message'));
        $this->getJson('/api/proyectos/PCL/codigo/commits')->assertOk()->assertJsonPath('data.commits.0.issues.0', 'PCL-1');

        // Fusionado: «Hecho» requiere aprobación (plantilla Scrum), así que el automatismo no la mueve.
        Carbon::setTestNow($t0->copy()->addMinutes(30));
        $this->gh['pulls'] = [['number' => 5, 'updated_at' => $t0->copy()->addMinutes(20)->toIso8601String()]];
        $this->gh['pull'] = $this->ghPull(5, 'PCL-1 ingreso seguro', 'closed', $t0->copy()->addMinutes(5), $t0->copy()->addMinutes(20), 30, 5);
        $this->postJson('/api/proyectos/PCL/codigo/sincronizar')->assertOk();

        $this->assertSame($review, $this->issueModel(1)->status_id);
        $this->assertTrue($this->asSystem(fn () => Activity::where('action', 'issue.auto_skip')->where('summary', 'like', '%requiere aprobación%')->exists()));
        $this->getJson('/api/proyectos/PCL/codigo/pr')->assertOk()->assertJsonPath('data.pull_requests.0.state', 'fusionado')->assertJsonPath('data.pull_requests.0.review_state', 'sin_revision');
    }

    /** S46 (KIT-03, RN-231): el código de la historia del kit también vincula commits, PR (título, descripción y rama). */
    public function test_kit_codes_link_commits_pull_requests_and_branches_like_the_project_key(): void
    {
        $t0 = Carbon::parse('2026-11-01 10:00:00');
        Carbon::setTestNow($t0);
        $this->issue('Expediente de entrega'); // PCL-1
        $this->issue('Pruebas del contrato'); // PCL-2
        $this->issue('Historia retirada'); // PCL-3
        $this->asSystem(function (): void {
            $this->issueModel(1)->forceFill(['kit_code' => 'ENT-01', 'kit_status' => 'vigente'])->save();
            $this->issueModel(2)->forceFill(['kit_code' => 'PRU-01', 'kit_status' => 'vigente'])->save();
            $this->issueModel(3)->forceFill(['kit_code' => 'OLD-01', 'kit_status' => 'retirada'])->save();
        });
        $this->connect();

        Carbon::setTestNow($t0->copy()->addMinutes(10));
        $this->gh['commits'] = [
            $this->ghCommit('S29 (PRU-01): contrato de la API', $t0->copy()->addMinutes(1)),
            $this->ghCommit('XENT-012 no es ninguna historia y OLD-01 está retirada', $t0->copy()->addMinutes(2)),
        ];
        $this->gh['pulls'] = [['number' => 7, 'updated_at' => $t0->copy()->addMinutes(5)->toIso8601String()]];
        $this->gh['pull'] = ['head' => ['ref' => 'feature/ent-01-expediente', 'sha' => sha1('pr7')], 'body' => 'Cierra los criterios de pru-01.'] + $this->ghPull(7, 'Expediente nuevo', 'open', $t0->copy()->addMinutes(5), null, 10, 2);
        $this->postJson('/api/proyectos/PCL/codigo/sincronizar')->assertOk();

        $links = fn () => $this->asSystem(fn () => IssueCodeLink::with('issue')->get()->map(fn ($l) => [$l->issue->kit_code, $l->commit_id ? 'commit' : 'pr'])->sort()->values()->all());
        $this->assertSame([['ENT-01', 'pr'], ['PRU-01', 'commit'], ['PRU-01', 'pr']], $links());
        $show = $this->getJson('/api/proyectos/PCL/incidencias/1')->assertOk();
        $this->assertSame(7, $show->json('data.code.pull_requests.0.number'));
        $show->assertJsonPath('data.kit_code', 'ENT-01');

        // El comando vuelve a vincular lo ya sincronizado (mensaje, título y rama; la descripción del PR no se guarda)
        // y se puede repetir sin duplicar.
        $this->asSystem(fn () => IssueCodeLink::query()->delete());
        $this->artisan('tfa:kit-links pcl')->expectsOutputToContain('2 vínculos nuevos')->assertSuccessful();
        $this->artisan('tfa:kit-links PCL')->expectsOutputToContain('0 vínculos nuevos')->assertSuccessful();
        $this->artisan('tfa:kit-links NOEXISTE')->assertFailed();
        $this->assertSame([['ENT-01', 'pr'], ['PRU-01', 'commit']], $links());
    }

    /** S47 (IAJ-01): la IA que firma los commits como coautora se guarda y, si no está registrada, se avisa al líder una vez por semana. */
    public function test_commit_coauthor_ai_is_stored_and_the_leader_is_warned_once_a_week(): void
    {
        $t0 = Carbon::parse('2026-12-14 10:00:00');
        Carbon::setTestNow($t0);
        $this->putJson('/api/proyectos/PCL/entregas/politica', ['gate_enabled' => false, 'risk_level' => 'medio', 'generator_providers' => ['openai']])->assertOk();
        $this->connect();
        Carbon::setTestNow($t0->copy()->addMinutes(10));
        $this->gh['commits'] = [
            $this->ghCommit("Arregla el ingreso\n\nCo-Authored-By: Claude <noreply@anthropic.com>", $t0->copy()->addMinutes(1)),
            $this->ghCommit("Otro cambio\n\nCo-authored-by: Codex <codex@openai.com>", $t0->copy()->addMinutes(2)),
        ];
        $this->postJson('/api/proyectos/PCL/codigo/sincronizar')->assertOk();

        $this->assertEqualsCanonicalizing([['anthropic'], ['openai']], $this->asSystem(fn () => DB::table('repo_commits')->pluck('ai_coauthors')->map(fn ($v) => json_decode($v, true))->all()));
        $notices = fn () => $this->asSystem(fn () => DB::table('notices')->where('kind', 'ai_generator')->get());
        $this->assertCount(1, $notices(), 'solo Anthropic: OpenAI ya está registrada');
        $this->assertStringContainsString('Anthropic', $notices()->first()->title);
        $this->assertSame($this->leader->id, $notices()->first()->user_id);

        Carbon::setTestNow($t0->copy()->addMinutes(30));
        $this->gh['commits'][] = $this->ghCommit("Más\n\nCo-Authored-By: Claude <noreply@anthropic.com>", $t0->copy()->addMinutes(20));
        $this->postJson('/api/proyectos/PCL/codigo/sincronizar')->assertOk();
        $this->assertCount(1, $notices(), 'una vez por semana');
    }

    public function test_releases_link_to_the_project_version_by_name(): void
    {
        $this->postJson('/api/proyectos/PCL/versiones', ['name' => '2.3', 'status' => 'en_curso'])->assertCreated();
        $this->gh['releases'] = [['id' => 1, 'tag_name' => 'v2.3.0', 'name' => 'v2.3.0', 'draft' => false, 'published_at' => now()->toIso8601String(), 'html_url' => 'https://github.com/gsc/portal/releases/v2.3.0']];
        $this->connect();

        $this->getJson('/api/proyectos/PCL/codigo/releases')->assertOk()->assertJsonPath('data.releases.0.version.name', '2.3');
        $this->getJson('/api/proyectos/PCL/versiones')->assertOk()->assertJsonPath('data.0.tags.0', 'v2.3.0');
    }

    public function test_the_github_webhook_needs_a_valid_signature(): void
    {
        $this->connect();
        $secret = $this->postJson('/api/proyectos/PCL/codigo/webhook-secreto')->assertOk()->json('data.secret');
        $token = $this->asSystem(fn () => Repository::value('hook_token'));
        $body = '{"zen":"hola"}';

        $this->call('POST', "/api/github/webhook/{$token}", [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256=falsa'], $body)->assertNotFound();
        $this->call('POST', '/api/github/webhook/'.str_repeat('a', 48), [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, $secret)], $body)->assertNotFound();
        $this->call('POST', "/api/github/webhook/{$token}", [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_GITHUB_EVENT' => 'push', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, $secret)], $body)->assertStatus(202);
        $this->assertNotNull($this->asSystem(fn () => Repository::value('last_hook_at')));
    }

    /** D-38-2 · El aviso de GitHub responde al instante: la sincronización va a la cola, una por repositorio. */
    public function test_the_github_webhook_answers_at_once_and_syncs_in_the_queue(): void
    {
        $this->connect();
        $secret = $this->postJson('/api/proyectos/PCL/codigo/webhook-secreto')->assertOk()->json('data.secret');
        $repo = $this->asSystem(fn () => Repository::first());
        $body = '{"ref":"refs/heads/main"}';
        $sign = fn (string $event) => ['CONTENT_TYPE' => 'application/json', 'HTTP_X_GITHUB_EVENT' => $event, 'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, $secret)];
        Queue::fake();

        $this->call('POST', "/api/github/webhook/{$repo->hook_token}", [], [], [], $sign('ping'), $body)->assertOk();
        Queue::assertNothingPushed();
        $this->call('POST', "/api/github/webhook/{$repo->hook_token}", [], [], [], $sign('push'), $body)->assertStatus(202);
        Queue::assertPushed(SyncRepository::class, fn (SyncRepository $job) => $job->repositoryId === $repo->id && $job->orgId === $this->org->id && $job->uniqueId() === (string) $repo->id);
    }

    /** D-38-2 · Un error pasajero de GitHub se reintenta; uno de token o permisos no, y queda anotado. */
    public function test_a_temporary_github_error_is_retried_and_a_permanent_one_is_not(): void
    {
        $this->connect();
        $repoId = $this->asSystem(fn () => Repository::value('id'));

        $this->gh['status'] = 503;
        $job = (new SyncRepository($this->org->id, $repoId))->withFakeQueueInteractions();
        $job->handle(app(OrgContext::class), app(RepoSync::class));
        $job->assertReleased(delay: 60);
        $this->assertStringContainsString('503', (string) $this->asSystem(fn () => Repository::value('last_sync_error')));

        $this->gh['status'] = 401;
        $job = (new SyncRepository($this->org->id, $repoId))->withFakeQueueInteractions();
        $job->handle(app(OrgContext::class), app(RepoSync::class));
        $job->assertNotReleased();
        $this->assertStringContainsString('token', (string) $this->asSystem(fn () => Repository::value('last_sync_error')));

        // «Sincronizar ahora» responde el error al momento y, si es pasajero, deja un reintento en la cola.
        Queue::fake();
        $this->postJson('/api/proyectos/PCL/codigo/sincronizar')->assertStatus(422)->assertJsonMissing(['message' => 'Se volverá a intentar solo en un minuto.']);
        Queue::assertNothingPushed();
        $this->gh['status'] = 502;
        $this->assertStringContainsString('Se volverá a intentar solo en un minuto.', $this->postJson('/api/proyectos/PCL/codigo/sincronizar')->assertStatus(422)->json('message'));
        Queue::assertPushed(SyncRepository::class, 1);
    }

    /** D-38-2 · Crear la rama de una incidencia se reintenta si GitHub falla por algo pasajero. */
    public function test_creating_an_issue_branch_is_retried_only_on_temporary_errors(): void
    {
        $this->issue('Pantalla de pagos'); // PCL-1
        $this->connect();
        $issueId = $this->issueModel(1)->id;

        $this->gh['status'] = 500;
        $job = (new CreateIssueBranch($this->org->id, $issueId))->withFakeQueueInteractions();
        $job->handle(app(OrgContext::class));
        $job->assertReleased(delay: 60);
        $this->assertFalse($this->asSystem(fn () => Activity::where('action', 'code.branch_error')->exists()));

        $this->gh['status'] = 403;
        $job = (new CreateIssueBranch($this->org->id, $issueId))->withFakeQueueInteractions();
        $job->handle(app(OrgContext::class));
        $job->assertNotReleased();
        $this->assertTrue($this->asSystem(fn () => Activity::where('action', 'code.branch_error')->exists()));
    }

    // ---------- Despliegues ----------

    public function test_developers_register_staging_but_not_production(): void
    {
        $dev = $this->addToProject('dev');
        [$staging, $prod] = [$this->env('staging'), $this->env('produccion')];

        $this->actingInOrg($dev, $this->org)->postJson('/api/proyectos/PCL/despliegues', ['environment_id' => $staging, 'version_label' => '1.0-rc1'])->assertCreated();
        $this->postJson('/api/proyectos/PCL/despliegues', ['environment_id' => $prod, 'version_label' => '1.0'])->assertForbidden();
        $client = $this->addToProject('cliente');
        $this->actingInOrg($client, $this->org)->postJson('/api/proyectos/PCL/despliegues', ['environment_id' => $staging, 'version_label' => '1.0'])->assertForbidden();
    }

    public function test_production_needs_the_second_factor_code_and_is_signed(): void
    {
        $prod = $this->env('produccion');
        $this->actingInOrg($this->leader, $this->org)->postJson('/api/proyectos/PCL/despliegues', ['environment_id' => $prod, 'version_label' => '1.0'])->assertStatus(422)->assertJsonPath('errors.code.0', 'Activa el segundo factor en Mi cuenta.');

        $secret = Totp::secret();
        UserMfa::create(['user_id' => $this->leader->id, 'secret_encrypted' => $secret, 'enabled_at' => now(), 'recovery_codes' => []]);
        $this->postJson('/api/proyectos/PCL/despliegues', ['environment_id' => $prod, 'version_label' => '1.0', 'code' => '000000'])->assertStatus(422);
        $this->postJson('/api/proyectos/PCL/despliegues', ['environment_id' => $prod, 'version_label' => '1.0', 'commit_sha' => str_repeat('a', 40), 'artifact_sha256' => str_repeat('b', 64), 'code' => Totp::code($secret, intdiv(time(), 30))])->assertCreated();

        $this->getJson('/api/proyectos/PCL/entornos')->assertOk()
            ->assertJsonPath('data.history.0.mfa', true)
            ->assertJsonPath('data.history.0.signature_ok', true)
            ->assertJsonPath('data.environments.2.current.version', '1.0');
        $this->assertTrue($this->asSystem(fn () => AuditLog::where('action', 'deploy.production')->exists()));
    }

    public function test_a_deployment_cannot_be_deleted_or_rewritten_and_tampering_is_detected(): void
    {
        $this->postJson('/api/proyectos/PCL/despliegues', ['environment_id' => $this->env('staging'), 'version_label' => '1.0-rc1'])->assertCreated();
        $id = $this->asSystem(fn () => Deployment::value('id'));

        $this->patchJson("/api/proyectos/PCL/despliegues/{$id}", ['status' => 'revertido'])->assertOk();
        $this->assertSame('revertido', $this->asSystem(fn () => Deployment::find($id)->status));

        $this->assertDatabaseError(fn () => DB::table('deployments')->where('id', $id)->update(['version_label' => '9.9']));
        $this->assertDatabaseError(fn () => DB::table('deployments')->where('id', $id)->delete());

        // Si alguien cambiara lo firmado saltándose la base, la firma ya no coincide.
        $d = $this->asSystem(fn () => Deployment::find($id));
        $d->version_label = '9.9';
        $this->assertFalse(app(DeploymentRegistry::class)->isValid($d));
    }

    // ---------- Ciclo de vida ----------

    public function test_phases_advance_only_when_their_gates_pass(): void
    {
        $qa = $this->addToProject('qa');
        $dev = $this->addToProject('dev');
        $this->actingInOrg($this->leader, $this->org)->postJson('/api/proyectos/PCL/ciclo/avanzar')->assertStatus(422);
        $gate = $this->getJson('/api/proyectos/PCL/ciclo')->json('data.phases.0.gates.0.id');

        $this->actingInOrg($dev, $this->org)->postJson("/api/proyectos/PCL/ciclo/puertas/{$gate}")->assertForbidden();
        $this->actingInOrg($qa, $this->org)->postJson("/api/proyectos/PCL/ciclo/puertas/{$gate}")->assertOk();
        $this->postJson('/api/proyectos/PCL/ciclo/avanzar')->assertOk();
        $this->getJson('/api/proyectos/PCL/ciclo')->assertJsonPath('data.current.name', 'Construcción');

        // «CI en verde» falla sin repositorio: bloquea, salvo que se apague el bloqueo.
        $this->postJson('/api/proyectos/PCL/ciclo/avanzar')->assertStatus(422);
        $this->putJson('/api/proyectos/PCL/ciclo', ['block' => false])->assertForbidden();
        $this->actingInOrg($this->leader, $this->org)->putJson('/api/proyectos/PCL/ciclo', ['block' => false])->assertOk();
        $this->actingInOrg($qa, $this->org)->postJson('/api/proyectos/PCL/ciclo/avanzar')->assertOk();
        $phase = $this->getJson('/api/proyectos/PCL/ciclo')->json('data.phases.1');
        $this->assertTrue($phase['forced']);
        $this->assertSame('aprobada', $phase['status']);
    }

    public function test_the_review_area_can_approve_gates_without_being_a_member(): void
    {
        $reviewer = $this->makeMember($this->org, 'revision');
        $gate = $this->getJson('/api/proyectos/PCL/ciclo')->json('data.phases.0.gates.0.id');
        $this->actingInOrg($reviewer, $this->org)->postJson("/api/proyectos/PCL/ciclo/puertas/{$gate}")->assertOk();
        $this->putJson('/api/proyectos/PCL/ciclo', ['block' => false])->assertForbidden();
    }

    public function test_orchestration_rejects_unknown_checks_and_keeps_phases_of_the_project(): void
    {
        $phases = $this->getJson('/api/proyectos/PCL/ciclo')->json('data.phases');
        $payload = array_map(fn ($p) => ['id' => $p['id'], 'name' => $p['name'], 'gates' => array_map(fn ($g) => ['id' => $g['id'], 'kind' => $g['kind'], 'check_key' => $g['check_key'], 'name' => $g['name']], $p['gates'])], $phases);

        $bad = $payload;
        $bad[0]['gates'][] = ['kind' => 'auto', 'check_key' => 'rm -rf'];
        $this->putJson('/api/proyectos/PCL/ciclo', ['phases' => $bad])->assertStatus(422);

        $payload[0]['name'] = 'Requisitos';
        unset($payload[4]);
        $this->putJson('/api/proyectos/PCL/ciclo', ['phases' => array_values($payload)])->assertOk();
        $this->getJson('/api/proyectos/PCL/ciclo')->assertJsonCount(4, 'data.phases')->assertJsonPath('data.phases.0.name', 'Requisitos');

        // Una fase de otro proyecto no se puede colar.
        $this->postJson('/api/proyectos', ['name' => 'Otro', 'key' => 'OTRO', 'template' => 'kanban', 'lifecycle' => 'devops', 'visibility' => 'privado'])->assertCreated();
        $foreign = $this->getJson('/api/proyectos/OTRO/ciclo')->json('data.phases.0.id');
        $this->putJson('/api/proyectos/PCL/ciclo', ['phases' => [['id' => $foreign, 'name' => 'Robada', 'gates' => []]]])->assertStatus(422);
    }

    public function test_changing_the_model_restarts_the_phases(): void
    {
        $this->putJson('/api/proyectos/PCL/ciclo', ['model' => 'cascada'])->assertOk();
        $this->getJson('/api/proyectos/PCL/ciclo')->assertJsonPath('data.model', 'cascada')->assertJsonPath('data.current.name', 'Requisitos')->assertJsonCount(6, 'data.phases');
    }

    // ---------- Versiones, requisitos y trazabilidad ----------

    public function test_issues_take_versions_and_requirements_only_from_their_project(): void
    {
        $this->postJson('/api/proyectos/PCL/versiones', ['name' => '1.0', 'status' => 'en_curso'])->assertCreated();
        $this->postJson('/api/proyectos', ['name' => 'Otro', 'key' => 'OTRO', 'template' => 'kanban', 'lifecycle' => 'agil', 'visibility' => 'privado'])->assertCreated();
        $this->postJson('/api/proyectos/OTRO/versiones', ['name' => '1.0'])->assertCreated();
        $foreignVersion = $this->asSystem(fn () => Version::whereHas('project', fn ($q) => $q->where('key', 'OTRO'))->value('id'));
        $ownVersion = $this->asSystem(fn () => Version::whereHas('project', fn ($q) => $q->where('key', 'PCL'))->value('id'));

        $this->issue('Requisito de pagos', ['type_id' => $this->typeId('requisito')]); // PCL-1
        $this->issue('Consulta preparada'); // PCL-2
        $this->issue('Tarea suelta'); // PCL-3
        $req = $this->issueModel(1)->id;

        $this->patchJson('/api/proyectos/PCL/incidencias/2', ['version_id' => $foreignVersion])->assertStatus(422);
        $this->patchJson('/api/proyectos/PCL/incidencias/2', ['requirement_ids' => [$this->issueModel(3)->id]])->assertStatus(422);
        $this->patchJson('/api/proyectos/PCL/incidencias/2', ['version_id' => $ownVersion, 'requirement_ids' => [$req], 'acceptance_criteria' => [['text' => 'Usa parámetros', 'done' => true]]])->assertOk();

        $this->postJson('/api/proyectos/PCL/despliegues', ['environment_id' => $this->env('staging'), 'version_id' => $ownVersion])->assertCreated();
        $this->getJson('/api/proyectos/PCL/ciclo/trazabilidad')->assertOk()
            ->assertJsonPath('data.0.key', 'PCL-1')
            ->assertJsonPath('data.0.issues.0.key', 'PCL-2')
            ->assertJsonPath('data.0.criteria_done', 1)
            ->assertJsonPath('data.0.deployed', 'Staging');
    }

    public function test_an_archived_project_does_not_accept_versions_or_deployments(): void
    {
        $this->putJson('/api/proyectos/PCL', ['status' => 'archivado'])->assertOk();
        $this->postJson('/api/proyectos/PCL/versiones', ['name' => '1.0'])->assertForbidden();
        $this->postJson('/api/proyectos/PCL/despliegues', ['environment_id' => $this->env('staging'), 'version_label' => '1.0'])->assertForbidden();
        $this->getJson('/api/proyectos/PCL/codigo')->assertOk();
    }

    // ---------- Webhooks de salida ----------

    public function test_webhooks_only_go_to_public_https_addresses(): void
    {
        foreach (['http://hooks.ejemplo.com/x', 'https://10.0.0.8/x', 'https://127.0.0.1/x', 'https://servicio.interno/x', 'https://usuario:clave@hooks.ejemplo.com/x', 'https://hooks.ejemplo.com:22/x'] as $url) {
            $this->postJson('/api/proyectos/PCL/integraciones/webhooks', ['name' => 'Malo', 'url' => $url, 'format' => 'generico', 'events' => ['issue.moved']])->assertStatus(422);
        }
        $this->postJson('/api/proyectos/PCL/integraciones/webhooks', ['name' => 'Bueno', 'url' => 'https://hooks.ejemplo.com/x', 'format' => 'generico', 'events' => ['comer.pizza']])->assertStatus(422);
        $this->assertSame(0, $this->asSystem(fn () => Webhook::count()));
    }

    public function test_a_signed_webhook_is_sent_when_an_issue_moves(): void
    {
        $secret = $this->postJson('/api/proyectos/PCL/integraciones/webhooks', ['name' => 'Sistema del cliente', 'url' => 'https://hooks.ejemplo.com/tfa', 'format' => 'generico', 'events' => ['issue.moved']])->assertCreated()->json('data.secret');
        $this->assertNotEmpty($secret);
        $this->getJson('/api/proyectos/PCL/integraciones')->assertOk()->assertJsonMissingPath('data.webhooks.0.secret_encrypted');
        $this->issue('Mover algo');

        $this->patchJson('/api/proyectos/PCL/incidencias/1', ['status_id' => $this->state('En progreso')])->assertOk();

        Http::assertSent(function (HttpRequest $request) use ($secret) {
            return $request->url() === 'https://hooks.ejemplo.com/tfa'
                && $request->header('X-TaskFlow-Event')[0] === 'issue.moved'
                && $request->header('X-TaskFlow-Signature')[0] === 'sha256='.hash_hmac('sha256', $request->body(), $secret)
                && $request->header('X-GestivaPro-Event')[0] === 'issue.moved'
                && $request->header('X-GestivaPro-Signature')[0] === 'sha256='.hash_hmac('sha256', $request->header('X-GestivaPro-Timestamp')[0].'.'.$request->body(), $secret)
                && str_contains($request->body(), 'PCL-1');
        });
    }

    // ---------- Ayudantes ----------

    private function connect(array $options = []): void
    {
        $this->actingInOrg($this->leader, $this->org)->putJson('/api/proyectos/PCL/codigo/conexion', ['repository' => 'gsc/portal', 'token' => self::TOKEN] + $options)->assertOk();
    }

    /** GitHub simulado: responde según la ruta pedida con lo que tenga $this->gh. */
    private function fakeGitHub(): void
    {
        Http::fake(function (HttpRequest $request) {
            $url = $request->url();
            if (! str_starts_with($url, 'https://api.github.com/repos/gsc/portal')) {
                return Http::response('', 200);
            }
            if ($this->gh['status'] !== 200) {
                return Http::response(['message' => 'Bad credentials'], $this->gh['status']);
            }
            $path = parse_url($url, PHP_URL_PATH);

            return Http::response(match (true) {
                str_ends_with($path, '/reviews') => [],
                str_ends_with($path, '/jobs') => ['jobs' => [['name' => 'Pruebas']]],
                (bool) preg_match('#/pulls/\d+$#', $path) => $this->gh['pull'],
                str_ends_with($path, '/pulls') => $this->gh['pulls'],
                str_ends_with($path, '/commits') => $this->gh['commits'],
                str_ends_with($path, '/actions/runs') => ['workflow_runs' => $this->gh['runs']],
                str_ends_with($path, '/releases') => $this->gh['releases'],
                str_ends_with($path, '/deployments') => [],
                default => ['default_branch' => 'main', 'permissions' => ['push' => false]],
            });
        });
    }

    private function ghCommit(string $message, Carbon $at): array
    {
        return ['sha' => sha1($message), 'commit' => ['message' => $message."\n\nDetalle", 'author' => ['name' => 'Luis', 'date' => $at->toIso8601String()]], 'author' => ['login' => 'luis'], 'html_url' => 'https://github.com/gsc/portal/commit/'.sha1($message)];
    }

    private function ghPull(int $number, string $title, string $state, Carbon $opened, ?Carbon $merged, int $add, int $del): array
    {
        return ['number' => $number, 'title' => $title, 'user' => ['login' => 'luis'], 'state' => $state, 'head' => ['ref' => 'pcl-1-ingreso', 'sha' => sha1("pr{$number}")], 'additions' => $add, 'deletions' => $del, 'created_at' => $opened->toIso8601String(), 'merged_at' => $merged?->toIso8601String(), 'closed_at' => $merged?->toIso8601String(), 'html_url' => "https://github.com/gsc/portal/pull/{$number}"];
    }

    private function assertDatabaseError(callable $callback): void
    {
        try {
            // Dentro de una transacción anidada (punto de guardado), para que el error no anule la prueba.
            $this->asSystem(fn () => DB::transaction($callback));
        } catch (QueryException $e) {
            $this->assertStringContainsString('despliegue', $e->getMessage());

            return;
        }
        $this->fail('La base permitió cambiar un despliegue firmado.');
    }

    private function addToProject(string $roleKey): User
    {
        $user = $this->makeMember($this->org, 'usuario');
        $role = $this->asSystem(fn () => Role::where('org_id', $this->org->id)->where('scope', 'project')->where('key', $roleKey)->value('id'));
        $this->actingInOrg($this->leader, $this->org)->postJson('/api/proyectos/PCL/equipo', ['email' => $user->email, 'role_id' => $role])->assertCreated();

        return $user;
    }

    private function issue(string $title, array $extra = []): void
    {
        $this->actingInOrg($this->leader, $this->org)->postJson('/api/proyectos/PCL/incidencias', $extra + ['type_id' => $this->typeId('tarea'), 'title' => $title])->assertCreated();
    }

    private function issueModel(int $number): Issue
    {
        return $this->asSystem(fn () => Issue::whereHas('project', fn ($q) => $q->where('key', 'PCL')->where('org_id', $this->org->id))->where('number', $number)->firstOrFail());
    }

    private function typeId(string $key): int
    {
        return $this->asSystem(fn () => IssueType::where('org_id', $this->org->id)->where('key', $key)->value('id'));
    }

    private function state(string $name): int
    {
        return $this->asSystem(fn () => WorkflowState::whereHas('project', fn ($q) => $q->where('key', 'PCL')->where('org_id', $this->org->id))->where('name', $name)->value('id'));
    }

    private function env(string $kind): int
    {
        return $this->asSystem(fn () => Environment::whereHas('project', fn ($q) => $q->where('key', 'PCL')->where('org_id', $this->org->id))->where('kind', $kind)->value('id'));
    }
}

<?php

namespace Tests\Feature;

use App\Models\Issue;
use App\Models\IssueType;
use App\Models\Organization;
use App\Models\ProjectFile;
use App\Models\Role;
use App\Models\User;
use App\Support\Files\Antivirus;
use App\Support\Tenancy\OrgContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * S7a · Colaboración: archivos (contenido real, antivirus, «en revisión»), documentación con historial,
 * formularios públicos (campo trampa, tiempo mínimo, enlace que cambia), importar CSV, personas y equipos
 * (visibilidad «Equipo»). Ataques: archivos disfrazados, otra organización, otro proyecto, sin permiso.
 */
class CollaborationTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    private User $leader;

    /** @var array{clean: bool, detail: string}|null null = el antivirus no responde */
    private ?array $avResult = ['clean' => true, 'detail' => 'Sin amenazas'];

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Storage::fake('local');
        $this->app->instance(Antivirus::class, new class($this) extends Antivirus
        {
            public function __construct(private readonly CollaborationTest $test) {}

            public function scan(string $content): array
            {
                return $this->test->avResult() ?? throw new \RuntimeException('sin antivirus');
            }
        });
        $this->org = $this->makeOrg('gsc', 'GSC', 'interna');
        $this->leader = $this->makeMember($this->org, 'lider_proyectos');
        $this->actingInOrg($this->leader, $this->org)->postJson('/api/proyectos', ['name' => 'Portal', 'key' => 'PCL', 'template' => 'scrum', 'lifecycle' => 'agil', 'visibility' => 'privado'])->assertCreated();
    }

    public function avResult(): ?array
    {
        return $this->avResult;
    }

    public function test_files_are_checked_by_content_and_antivirus(): void
    {
        $up = fn (string $name, string $content, array $extra = []) => $this->post('/api/proyectos/PCL/archivos', ['file' => UploadedFile::fake()->createWithContent($name, $content)] + $extra, ['Accept' => 'application/json']);

        $up('acta.pdf', "%PDF-1.7\nacta")->assertCreated()->assertJsonPath('data.scan_status', 'limpio');
        $up('informe.pdf', '<?php system($_GET[1]);')->assertStatus(422); // disfrazado de PDF
        $up('logo.svg', '<svg onload="alert(1)"></svg>')->assertStatus(422);
        $up('nota.txt', '<script>alert(1)</script>')->assertStatus(422);
        $up('nota.txt', "Reunión del lunes\nAcuerdos")->assertCreated();

        // Infectado: se bloquea y no se descarga.
        $this->avResult = ['clean' => false, 'detail' => 'Eicar-Test-Signature'];
        $up('virus.txt', 'contenido de prueba')->assertStatus(422);
        $infected = $this->asSystem(fn () => ProjectFile::where('scan_status', 'infectado')->value('id'));
        $this->get("/api/proyectos/PCL/archivos/{$infected}/descargar", ['Accept' => 'application/json'])->assertStatus(409);

        // Sin antivirus: queda en revisión; el comando lo revisa cuando vuelve.
        $this->avResult = null;
        $pending = $up('plan.pdf', "%PDF-1.7\nplan")->assertCreated()->json('data.id');
        $this->get("/api/proyectos/PCL/archivos/{$pending}/descargar", ['Accept' => 'application/json'])->assertStatus(409);
        $this->avResult = ['clean' => true, 'detail' => 'Sin amenazas'];
        $this->artisan('tfa:files-scan')->assertSuccessful();
        $this->get("/api/proyectos/PCL/archivos/{$pending}/descargar")->assertOk();
    }

    public function test_audit_files_and_finding_attachments_need_security_view(): void
    {
        $this->post('/api/proyectos/PCL/archivos', ['file' => UploadedFile::fake()->createWithContent('carta.pdf', "%PDF-1.7\ncarta"), 'category' => 'auditoria'], ['Accept' => 'application/json'])->assertCreated();
        $id = $this->asSystem(fn () => ProjectFile::value('id'));
        $client = $this->addToProject('cliente');
        $this->actingInOrg($client, $this->org)->getJson('/api/proyectos/PCL/archivos')->assertJsonCount(0, 'data.files');
        $this->get("/api/proyectos/PCL/archivos/{$id}/descargar", ['Accept' => 'application/json'])->assertNotFound();
    }

    public function test_doc_pages_keep_versions_and_do_not_overwrite_others(): void
    {
        $id = $this->postJson('/api/proyectos/PCL/documentacion', ['template' => 'despliegue'])->assertCreated()->json('data.id');
        $page = $this->getJson("/api/proyectos/PCL/documentacion/{$id}")->assertOk();
        $this->assertSame('Manual de despliegue', $page->json('data.title'));
        $this->putJson("/api/proyectos/PCL/documentacion/{$id}", ['title' => 'Manual de despliegue', 'body' => 'Versión 2', 'base_version' => 1])->assertOk();
        $this->putJson("/api/proyectos/PCL/documentacion/{$id}", ['title' => 'Manual de despliegue', 'body' => 'Pisaría la 2', 'base_version' => 1])->assertStatus(409);
        $this->postJson("/api/proyectos/PCL/documentacion/{$id}/versiones/1/recuperar")->assertOk();
        $this->assertSame(3, $this->getJson("/api/proyectos/PCL/documentacion/{$id}")->json('data.version'));
        $this->assertCount(3, $this->getJson("/api/proyectos/PCL/documentacion/{$id}")->json('data.versions'));
    }

    public function test_public_form_creates_issue_and_stops_robots(): void
    {
        $type = $this->asSystem(fn () => IssueType::where('org_id', $this->org->id)->where('key', 'bug')->value('id'));
        $form = $this->postJson('/api/proyectos/PCL/formularios', ['name' => 'Reporte de errores', 'access' => 'publico', 'type_id' => $type, 'fields' => [
            ['label' => 'Qué pasó', 'type' => 'texto_largo', 'required' => true],
            ['label' => 'Pantalla', 'type' => 'lista', 'required' => true, 'options' => ['Pagos', 'Ingreso']],
            ['label' => 'Correo de contacto', 'type' => 'correo', 'required' => false],
        ]])->assertCreated()->json('data');
        $token = basename($form['url']);

        $this->flushSession();
        app('auth')->forgetGuards();
        $view = $this->getJson("/api/formularios/{$token}")->assertOk();
        $stamp = $view->json('data.stamp');
        $fields = ['campos' => ['que_paso' => 'No carga el pago', 'pantalla' => 'Pagos', 'correo_de_contacto' => 'cliente@example.com']];

        $this->postJson("/api/formularios/{$token}", $fields + ['stamp' => $stamp])->assertStatus(422); // demasiado rápido
        $this->travel(5)->seconds();
        $this->postJson("/api/formularios/{$token}", $fields + ['stamp' => $stamp, 'sitio_web' => 'http://spam.test'])->assertStatus(422); // campo trampa
        $this->postJson("/api/formularios/{$token}", $fields + ['stamp' => '1.firmafalsa'])->assertStatus(422);
        $this->postJson("/api/formularios/{$token}", ['campos' => ['pantalla' => 'Otra'], 'stamp' => $stamp])->assertStatus(422);
        Cache::flush(); // el límite de 5 envíos por minuto e IP ya se alcanzó con los intentos de robot
        $this->postJson("/api/formularios/{$token}", $fields + ['stamp' => $stamp])->assertCreated();
        $issue = $this->asSystem(fn () => Issue::orderByDesc('id')->first());
        $this->assertStringContainsString('No carga el pago', $issue->description);

        // Al cambiar el enlace, el anterior deja de funcionar.
        $this->actingInOrg($this->leader, $this->org)->postJson("/api/proyectos/PCL/formularios/{$form['id']}/enlace")->assertOk();
        $this->flushSession();
        app('auth')->forgetGuards();
        $this->getJson("/api/formularios/{$token}")->assertNotFound();
    }

    public function test_internal_form_needs_session_and_project_view(): void
    {
        $type = $this->asSystem(fn () => IssueType::where('org_id', $this->org->id)->where('key', 'tarea')->value('id'));
        $form = $this->postJson('/api/proyectos/PCL/formularios', ['name' => 'Solicitud de cambio', 'access' => 'interno', 'type_id' => $type, 'fields' => [['label' => 'Pedido', 'type' => 'texto', 'required' => true]]])->assertCreated()->json('data');
        $token = basename($form['url']);
        $other = $this->makeOrg('andina');
        $outsider = $this->makeMember($other, 'usuario');
        $this->actingInOrg($outsider, $other)->getJson("/api/formularios/{$token}")->assertNotFound();
        $this->flushSession();
        app('auth')->forgetGuards();
        $this->getJson("/api/formularios/{$token}")->assertStatus(401);
    }

    public function test_import_previews_errors_and_is_all_or_nothing(): void
    {
        $csv = "Código;Tipo;Título;Prioridad;Vence;Responsable (correo)\n;Tarea;Primera;Alta;2026-12-01;\n;Tarea;Segunda;Urgente;31/12/2026;\n";
        $bad = $this->post('/api/proyectos/PCL/importar/vista-previa', ['file' => UploadedFile::fake()->createWithContent('i.csv', $csv)], ['Accept' => 'application/json'])->assertOk();
        $this->assertSame(1, $bad->json('data.errors'));
        $this->assertNull($bad->json('data.token'));

        $csv = "Código;Tipo;Título;Prioridad;Vence\n;Tarea;Primera;Alta;2026-12-01\n;Bug;Segunda;Baja;31/12/2026\n";
        $ok = $this->post('/api/proyectos/PCL/importar/vista-previa', ['file' => UploadedFile::fake()->createWithContent('i.csv', $csv)], ['Accept' => 'application/json'])->assertOk();
        $this->assertSame(2, $ok->json('data.creates'));
        $this->postJson('/api/proyectos/PCL/importar', ['token' => $ok->json('data.token')])->assertOk();
        $this->postJson('/api/proyectos/PCL/importar', ['token' => $ok->json('data.token')])->assertStatus(422); // no se repite
        $this->assertSame(2, $this->asSystem(fn () => Issue::count()));

        // Actualizar por código.
        $csv = "Código;Prioridad\nPCL-1;Crítica\n";
        $up = $this->post('/api/proyectos/PCL/importar/vista-previa', ['file' => UploadedFile::fake()->createWithContent('u.csv', $csv)], ['Accept' => 'application/json'])->assertOk();
        $this->assertSame(1, $up->json('data.updates'));
        $this->postJson('/api/proyectos/PCL/importar', ['token' => $up->json('data.token')])->assertOk();
        $this->assertSame('critica', $this->asSystem(fn () => Issue::where('number', 1)->value('priority')));

        $client = $this->addToProject('cliente');
        $this->actingInOrg($client, $this->org)->post('/api/proyectos/PCL/importar/vista-previa', ['file' => UploadedFile::fake()->createWithContent('i.csv', $csv)], ['Accept' => 'application/json'])->assertForbidden();
    }

    public function test_person_card_and_team_visibility(): void
    {
        $dev = $this->addToProject('dev');
        // Con otro proyecto delante y una tarea asignada: la clave debe ser la de su proyecto y la actividad no debe fallar.
        $this->postJson('/api/proyectos', ['name' => 'Antes', 'key' => 'AAA', 'template' => 'kanban', 'lifecycle' => 'agil', 'visibility' => 'privado'])->assertCreated();
        $type = $this->asSystem(fn () => IssueType::where('org_id', $this->org->id)->where('key', 'tarea')->value('id'));
        $this->postJson('/api/proyectos/PCL/incidencias', ['type_id' => $type, 'title' => 'Tarea de Luis', 'assignee_id' => $dev->id])->assertCreated();
        $mine = $this->getJson("/api/personas/{$dev->id}")->assertOk();
        $this->assertSame('PCL-1', $mine->json('data.tasks.0.key'));
        $user = $this->makeMember($this->org, 'usuario');
        $card = $this->actingInOrg($user, $this->org)->getJson("/api/personas/{$dev->id}")->assertOk();
        $this->assertSame([], $card->json('data.projects')); // no comparte proyectos
        $this->assertNull($card->json('data.permissions'));
        $this->assertNull($card->json('data.email'));
        $this->getJson('/api/proyectos/PCL')->assertNotFound();

        // Equipo con visibilidad «Equipo»: ahora lo ve, solo para ver.
        $team = $this->actingInOrg($this->leader, $this->org)->postJson('/api/equipos', ['name' => 'Desarrollo SaaS', 'member_ids' => [$user->id]])->assertCreated()->json('data.id');
        $this->putJson('/api/proyectos/PCL', ['visibility' => 'equipo'])->assertOk();
        $this->putJson('/api/proyectos/PCL/equipos', ['team_ids' => [$team]])->assertOk();
        $this->actingInOrg($user, $this->org)->getJson('/api/proyectos/PCL')->assertOk();
        $this->postJson('/api/proyectos/PCL/incidencias', ['type_id' => 1, 'title' => 'No debería'])->assertForbidden();
        $this->postJson('/api/equipos', ['name' => 'Otro'])->assertForbidden();

        // Invitar a todo el equipo con un rol.
        $role = $this->asSystem(fn () => Role::where('org_id', $this->org->id)->where('scope', 'project')->where('key', 'qa')->value('id'));
        $this->actingInOrg($this->leader, $this->org)->postJson('/api/proyectos/PCL/equipos/invitar', ['team_id' => $team, 'role_id' => $role])->assertOk();
        $this->assertTrue($this->asSystem(fn () => DB::table('project_members')->where('user_id', $user->id)->exists()));
    }

    public function test_other_org_cannot_reach_collaboration_data(): void
    {
        $this->post('/api/proyectos/PCL/archivos', ['file' => UploadedFile::fake()->createWithContent('acta.pdf', "%PDF-1.7\nacta")], ['Accept' => 'application/json'])->assertCreated();
        $page = $this->postJson('/api/proyectos/PCL/documentacion', ['title' => 'Arquitectura', 'body' => 'x'])->json('data.id');
        $team = $this->postJson('/api/equipos', ['name' => 'Equipo'])->json('data.id');
        $file = $this->asSystem(fn () => ProjectFile::value('id'));
        $other = $this->makeOrg('andina');
        $outsider = $this->makeMember($other, 'revision');
        $this->actingInOrg($outsider, $other)->get("/api/proyectos/PCL/archivos/{$file}/descargar", ['Accept' => 'application/json'])->assertNotFound();
        $this->getJson("/api/proyectos/PCL/documentacion/{$page}")->assertNotFound();
        $this->getJson("/api/personas/{$this->leader->id}")->assertNotFound();
        $this->putJson("/api/equipos/{$team}", ['name' => 'robado'])->assertForbidden();
        app(OrgContext::class)->setOrg($other->id);
        foreach (['files', 'doc_pages', 'doc_page_versions', 'forms', 'teams', 'team_members'] as $table) {
            $this->assertSame([], DB::select("select id from {$table}"), $table);
        }
    }

    private function addToProject(string $roleKey): User
    {
        $user = $this->makeMember($this->org, 'usuario');
        $role = $this->asSystem(fn () => Role::where('org_id', $this->org->id)->where('scope', 'project')->where('key', $roleKey)->value('id'));
        $this->actingInOrg($this->leader, $this->org)->postJson('/api/proyectos/PCL/equipo', ['email' => $user->email, 'role_id' => $role])->assertCreated();

        return $user;
    }
}

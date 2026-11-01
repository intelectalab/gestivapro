<?php

namespace Tests\Feature;

use App\Mail\NoticeMail;
use App\Models\AuditLog;
use App\Models\Finding;
use App\Models\IssueType;
use App\Models\Organization;
use App\Models\Project;
use App\Models\ReportSchedule;
use App\Models\Role;
use App\Models\SecAsset;
use App\Models\Sprint;
use App\Models\SprintSnapshot;
use App\Models\User;
use App\Support\Tenancy\OrgContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * S8 · Reportes y dashboards: datos solo de lo visible (seguridad con «Ver seguridad»), exportar CSV
 * (sin fórmulas), Excel y PDF reales, bitácora de descargas, dashboards compartidos con los datos de quien
 * mira, reportes programados al propio correo, foto diaria de sprints. Ataques: otra organización, otro rol.
 */
class ReportsTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    private User $leader;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->org = $this->makeOrg('gsc', 'GSC', 'interna');
        $this->leader = $this->makeMember($this->org, 'lider_proyectos');
        $this->actingInOrg($this->leader, $this->org)->postJson('/api/proyectos', ['name' => 'Portal de Pagos', 'key' => 'PCL', 'template' => 'scrum', 'lifecycle' => 'agil', 'visibility' => 'privado'])->assertCreated();
        $type = $this->asSystem(fn () => IssueType::where('org_id', $this->org->id)->where('key', 'tarea')->value('id'));
        $this->postJson('/api/proyectos/PCL/incidencias', ['type_id' => $type, 'title' => '=HYPERLINK("http://malo.test")', 'points' => 3])->assertCreated();
        $this->postJson('/api/proyectos/PCL/incidencias', ['type_id' => $type, 'title' => 'Pantalla de pagos', 'points' => 5])->assertCreated();
        $this->asSystem(function () {
            $p = Project::where('key', 'PCL')->first();
            $asset = SecAsset::forceCreate(['org_id' => $this->org->id, 'project_id' => $p->id, 'kind' => 'repo', 'name' => 'repo', 'ref' => 'https://github.com/x/y', 'criticality' => 'alta']);
            Finding::forceCreate(['org_id' => $this->org->id, 'project_id' => $p->id, 'asset_id' => $asset->id, 'fingerprint' => str_repeat('a', 64), 'title' => 'Inyección SQL', 'category' => 'sast', 'engine' => 'opengrep', 'severity' => 'alta', 'priority' => 'critica', 'status' => 'nuevo', 'first_seen_at' => now()->subDays(10), 'last_seen_at' => now(), 'due_on' => today()->subDays(3)]);
        });
    }

    public function test_reports_and_real_exports(): void
    {
        $avance = $this->getJson('/api/reportes/avance')->assertOk();
        $this->assertSame('PCL', $avance->json('data.rows.0.0'));
        $this->assertSame(1, $this->getJson('/api/reportes/sla')->json('data.summary.2.value')); // 1 vencido

        $csv = $this->get('/api/reportes/incidencias/descargar.csv')->assertOk();
        $this->assertStringContainsString("'=HYPERLINK", $csv->getContent()); // no se ejecuta como fórmula
        $xlsx = $this->get('/api/reportes/hallazgos/descargar.xlsx')->assertOk();
        $this->assertStringStartsWith("PK\x03\x04", $xlsx->getContent());
        $pdf = $this->get('/api/reportes/entregas/descargar.pdf')->assertOk();
        $this->assertStringStartsWith('%PDF-', $pdf->getContent());
        $this->assertSame(3, $this->asSystem(fn () => AuditLog::where('action', 'report.download')->count()));
        $this->get('/api/reportes/inventado/descargar.pdf')->assertNotFound();
    }

    public function test_security_reports_only_where_user_sees_security(): void
    {
        $client = $this->addToProject('cliente');
        $this->actingInOrg($client, $this->org);
        $this->assertSame([], $this->getJson('/api/reportes/hallazgos')->assertOk()->json('data.rows'));
        $this->assertSame(0, collect($this->getJson('/api/widgets/findings')->json('data.data'))->sum('value'));
        $this->assertNotContains('hallazgos', collect($this->getJson('/api/reportes')->json('data.templates'))->pluck('key')->all());
        // La búsqueda tampoco le muestra hallazgos.
        $this->assertFalse(collect($this->getJson('/api/buscar?q=inyeccion')->json('data.results'))->contains('type', 'hallazgo'));
        $this->actingInOrg($this->leader, $this->org);
        $this->assertTrue(collect($this->getJson('/api/buscar?q=inyeccion')->json('data.results'))->contains('type', 'hallazgo'));
    }

    public function test_dashboards_are_personal_and_shared_ones_use_viewer_data(): void
    {
        $mine = $this->getJson('/api/dashboards')->assertOk()->json('data.mine.0');
        $this->assertNotEmpty($mine['widgets']); // de fábrica según el rol
        $this->putJson("/api/dashboards/{$mine['id']}", ['shared' => true, 'widgets' => [['type' => 'findings', 'projects' => ['PCL']]]])->assertOk();
        $this->putJson("/api/dashboards/{$mine['id']}", ['widgets' => [['type' => 'inventado']]])->assertStatus(422);

        $user = $this->makeMember($this->org, 'usuario'); // no ve PCL
        $this->actingInOrg($user, $this->org);
        $shared = $this->getJson('/api/dashboards')->json('data.shared');
        $this->assertSame('Mi dashboard', $shared[0]['name']);
        $this->assertSame(0, $this->getJson('/api/widgets/findings?projects=PCL')->json('data.projects')); // compartir no abre acceso
        $this->putJson("/api/dashboards/{$mine['id']}", ['name' => 'robado'])->assertNotFound();
    }

    public function test_project_reports_burndown_and_snapshot(): void
    {
        $this->asSystem(fn () => Sprint::where('org_id', $this->org->id)->update(['status' => 'activo', 'starts_on' => today()->subDays(3), 'ends_on' => today()->addDays(10)]));
        $sprint = $this->asSystem(fn () => Sprint::where('org_id', $this->org->id)->first());
        $this->asSystem(fn () => DB::table('issues')->update(['sprint_id' => $sprint->id]));
        $r = $this->getJson('/api/proyectos/PCL/informes')->assertOk();
        $this->assertFalse($r->json('data.burndown.exact')); // sin fotos todavía: aproximado
        $this->artisan('tfa:sprint-snapshot')->assertSuccessful();
        $this->assertSame(8, $this->asSystem(fn () => SprintSnapshot::value('total_points')));
        $this->assertTrue($this->getJson('/api/proyectos/PCL/informes')->json('data.burndown.exact'));
        $client = $this->addToProject('cliente');
        $this->actingInOrg($client, $this->org)->getJson('/api/proyectos/PCL/informes')->assertOk()->assertJsonPath('data.security', null);
    }

    public function test_scheduled_reports_go_only_to_their_owner(): void
    {
        $this->postJson('/api/reportes-programados', ['report' => 'avance', 'frequency' => 'semanal', 'filters' => ['projects' => ['PCL']]])->assertCreated();
        $this->postJson('/api/reportes-programados', ['report' => 'avance', 'frequency' => 'diario'])->assertStatus(422);
        $this->artisan('tfa:report-schedules --force')->assertSuccessful();
        Mail::assertSent(NoticeMail::class, fn ($m) => $m->hasTo($this->leader->email) && $m->file !== null && str_starts_with($m->file['data'], '%PDF-'));
        $this->assertNotNull($this->asSystem(fn () => ReportSchedule::value('last_sent_at')));
        $other = $this->makeMember($this->org, 'usuario');
        $id = $this->asSystem(fn () => ReportSchedule::value('id'));
        $this->actingInOrg($other, $this->org)->deleteJson("/api/reportes-programados/{$id}")->assertNotFound();
    }

    public function test_other_org_gets_nothing(): void
    {
        $this->postJson('/api/dashboards', ['name' => 'Privado'])->assertCreated();
        $outsider = $this->makeMember($this->makeOrg('andina'), 'revision');
        $this->actingInOrg($outsider, Organization::where('slug', 'andina')->first());
        $this->assertSame([], $this->getJson('/api/reportes/avance')->json('data.rows'));
        $this->assertSame([], $this->getJson('/api/dashboards')->json('data.shared'));
        $this->getJson('/api/proyectos/PCL/informes')->assertNotFound();
        app(OrgContext::class)->setOrg(Organization::where('slug', 'andina')->value('id'));
        foreach (['dashboards', 'report_schedules', 'sprint_snapshots'] as $table) {
            $this->assertSame(0, (int) DB::selectOne("select count(*) as n from {$table} where org_id <> ?", [Organization::where('slug', 'andina')->value('id')])->n, $table);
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

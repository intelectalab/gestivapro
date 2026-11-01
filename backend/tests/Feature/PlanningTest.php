<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\IssueType;
use App\Models\Notice;
use App\Models\Organization;
use App\Models\Project;
use App\Models\Role;
use App\Models\TimeEntry;
use App\Models\User;
use App\Models\WorkflowState;
use App\Support\Tenancy\OrgContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * S6 · Planificación: fechas y Gantt, dependencias (avisan; bloquean solo si el proyecto lo pide; sin
 * círculos), horas (quién ve qué, 7 días para corregir), carga, objetivos, portafolios y riesgos.
 * Ataques: otra organización, otro proyecto, horas ajenas y rol sin permiso.
 */
class PlanningTest extends TestCase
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
        $this->actingInOrg($this->leader, $this->org)->postJson('/api/proyectos', ['name' => 'Portal', 'key' => 'PCL', 'template' => 'scrum', 'lifecycle' => 'agil', 'visibility' => 'privado'])->assertCreated();
        foreach (['Consulta preparada', 'Token CSRF', 'Exportar pagos'] as $title) {
            $this->postJson('/api/proyectos/PCL/incidencias', ['type_id' => $this->type(), 'title' => $title])->assertCreated();
        }
    }

    public function test_dates_estimates_and_gantt(): void
    {
        $this->patchJson('/api/proyectos/PCL/incidencias/1', ['start_on' => today()->addDays(5)->toDateString(), 'due_on' => today()->toDateString()])->assertStatus(422); // inicio después del vencimiento
        $this->patchJson('/api/proyectos/PCL/incidencias/1', ['start_on' => today()->toDateString(), 'due_on' => today()->addDays(3)->toDateString(), 'estimate_hours' => 6])->assertOk();
        $gantt = $this->getJson('/api/proyectos/PCL/gantt')->assertOk();
        $this->assertSame([1], collect($gantt->json('data.issues'))->pluck('number')->all());
        $this->assertCount(2, $gantt->json('data.undated'));
        $this->getJson('/api/proyectos/PCL/incidencias/1')->assertJsonPath('data.estimate_hours', 6);
    }

    public function test_dependencies_warn_block_only_when_asked_and_reject_cycles(): void
    {
        $this->postJson('/api/proyectos/PCL/dependencias', ['blocker' => 1, 'blocked' => 2])->assertCreated();
        $this->postJson('/api/proyectos/PCL/dependencias', ['blocker' => 2, 'blocked' => 3])->assertCreated();
        $this->postJson('/api/proyectos/PCL/dependencias', ['blocker' => 3, 'blocked' => 1])->assertStatus(422); // círculo
        $this->postJson('/api/proyectos/PCL/dependencias', ['blocker' => 1, 'blocked' => 1])->assertStatus(422);
        $this->assertSame('PCL-1', $this->getJson('/api/proyectos/PCL/incidencias/2')->json('data.blocked_by.0.key'));

        $done = $this->asSystem(fn () => WorkflowState::where('project_id', $this->project()->id)->where('category', 'terminado')->value('id'));
        $this->patchJson('/api/proyectos/PCL/incidencias/2', ['status_id' => $done])->assertOk(); // de fábrica solo avisa
        $this->patchJson('/api/proyectos/PCL/incidencias/2', ['status_id' => $this->asSystem(fn () => WorkflowState::where('project_id', $this->project()->id)->orderBy('position')->value('id'))])->assertOk();
        $this->putJson('/api/proyectos/PCL', ['block_closing_blocked' => true])->assertOk();
        $this->patchJson('/api/proyectos/PCL/incidencias/2', ['status_id' => $done])->assertStatus(422)->assertJsonPath('errors.status_id.0', 'Está bloqueada por PCL-1 (abierta). Termínala primero.');

        // Un desarrollador sin «Editar todas»… el rol dev sí la tiene; un analista también. El cliente no.
        $client = $this->addToProject('cliente');
        $this->actingInOrg($client, $this->org)->postJson('/api/proyectos/PCL/dependencias', ['blocker' => 3, 'blocked' => 2])->assertForbidden();
    }

    public function test_time_entries_visibility_and_seven_day_window(): void
    {
        $dev = $this->addToProject('dev');
        $other = $this->addToProject('dev');
        $this->actingInOrg($dev, $this->org)->postJson('/api/tiempo', ['project' => 'PCL', 'issue' => 1, 'worked_on' => today()->toDateString(), 'hours' => 2.5, 'note' => 'Consulta'])->assertCreated();
        $this->postJson('/api/tiempo', ['project' => 'PCL', 'worked_on' => today()->subDays(10)->toDateString(), 'hours' => 1])->assertStatus(422); // más de 7 días
        $this->postJson('/api/tiempo', ['project' => 'PCL', 'worked_on' => today()->addDay()->toDateString(), 'hours' => 1])->assertStatus(422); // futuro
        $id = $this->asSystem(fn () => TimeEntry::value('id'));

        // Otra persona del equipo no ve ni toca mis horas.
        $this->actingInOrg($other, $this->org)->getJson('/api/tiempo')->assertJsonCount(0, 'data.rows');
        $this->getJson('/api/tiempo?scope=equipo')->assertJsonCount(0, 'data.rows');
        $this->patchJson("/api/tiempo/{$id}", ['hours' => 9])->assertNotFound();

        // El líder ve las del equipo; pasados 7 días, el dueño ya no corrige y el líder sí.
        $this->actingInOrg($this->leader, $this->org)->getJson('/api/tiempo?scope=equipo')->assertJsonCount(1, 'data.rows');
        $this->asSystem(fn () => TimeEntry::whereKey($id)->update(['worked_on' => today()->subDays(9)]));
        $this->actingInOrg($dev, $this->org)->patchJson("/api/tiempo/{$id}", ['hours' => 3])->assertForbidden();
        $this->actingInOrg($this->leader, $this->org)->patchJson("/api/tiempo/{$id}", ['hours' => 3])->assertOk();
        $this->assertTrue($this->asSystem(fn () => AuditLog::where('action', 'time.update')->exists()));

        // Temporizador.
        $this->actingInOrg($dev, $this->org)->postJson('/api/tiempo/temporizador', ['project' => 'PCL', 'issue' => 2])->assertOk();
        $this->travel(30)->minutes();
        $this->deleteJson('/api/tiempo/temporizador')->assertOk();
        $this->assertSame(30, $this->asSystem(fn () => TimeEntry::where('source', 'temporizador')->value('minutes')));

        // El cliente no registra horas.
        $client = $this->addToProject('cliente');
        $this->actingInOrg($client, $this->org)->postJson('/api/tiempo', ['project' => 'PCL', 'worked_on' => today()->toDateString(), 'hours' => 1])->assertForbidden();
    }

    public function test_workload_uses_estimates_due_this_week_and_capacity_only_by_admin(): void
    {
        $dev = $this->addToProject('dev');
        $this->actingInOrg($this->leader, $this->org)->patchJson('/api/proyectos/PCL/incidencias/1', ['assignee_id' => $dev->id, 'due_on' => today()->toDateString(), 'estimate_hours' => 30])->assertOk();
        $this->patchJson('/api/proyectos/PCL/incidencias/2', ['assignee_id' => $dev->id, 'due_on' => today()->toDateString(), 'estimate_hours' => 14])->assertOk();
        $row = collect($this->getJson('/api/carga')->assertOk()->json('data.rows'))->firstWhere('user_id', $dev->id);
        $this->assertEquals(44, $row['assigned']);
        $this->assertSame(110, $row['pct']);
        $this->putJson("/api/carga/{$dev->id}", ['capacity_hours' => 30])->assertForbidden();
        $admin = $this->makeMember($this->org, 'admin');
        $this->actingInOrg($admin, $this->org)->putJson("/api/carga/{$dev->id}", ['capacity_hours' => 30]);
    }

    public function test_objectives_portfolios_and_their_permissions(): void
    {
        $payload = ['title' => 'Entregar sin observaciones', 'period' => today()->year.'-T'.today()->quarter, 'project_ids' => [$this->project()->id], 'key_results' => [
            ['title' => 'Avance de incidencias', 'kind' => 'auto', 'metric' => 'issues_done', 'target' => 100],
            ['title' => 'Clientes piloto', 'kind' => 'manual', 'target' => 3, 'current' => 1, 'unit' => 'clientes'],
        ]];
        $this->postJson('/api/objetivos', $payload)->assertCreated();
        $o = $this->getJson('/api/objetivos')->assertOk()->json('data.objectives.0');
        $this->assertEquals(0, $o['key_results'][0]['value']); // 0 de 3 terminadas
        $this->assertSame(33, $o['key_results'][1]['progress']);

        $user = $this->makeMember($this->org, 'usuario');
        $this->actingInOrg($user, $this->org)->postJson('/api/objetivos', $payload)->assertForbidden();
        $this->assertSame([], $this->getJson('/api/objetivos')->json('data.objectives.0.projects')); // no ve el proyecto privado
        $this->patchJson("/api/resultados-clave/{$o['key_results'][1]['id']}", ['current' => 3])->assertForbidden();

        $this->actingInOrg($this->leader, $this->org)->postJson('/api/portafolios', ['name' => 'SaaS propios', 'project_ids' => [$this->project()->id]])->assertCreated();
        $this->assertSame('PCL', $this->getJson('/api/portafolios')->json('data.portfolios.0.projects.0.key'));
        $this->actingInOrg($user, $this->org)->postJson('/api/portafolios', ['name' => 'Otro'])->assertForbidden();
    }

    public function test_risks_permissions_suggestion_and_high_alert(): void
    {
        $dev = $this->addToProject('dev');
        $this->actingInOrg($dev, $this->org)->postJson('/api/proyectos/PCL/riesgos', ['title' => 'Proveedor cambia su API', 'probability' => 4, 'impact' => 4, 'status' => 'cerrado'])->assertCreated();
        $risk = $this->getJson('/api/proyectos/PCL/riesgos')->json('data.risks.0');
        $this->assertSame('abierto', $risk['status']); // quien solo registra no elige el estado
        $this->assertSame(16, $risk['score']);
        $this->patchJson("/api/proyectos/PCL/riesgos/{$risk['id']}", ['status' => 'mitigando'])->assertForbidden();
        $this->assertSame(1, $this->asSystem(fn () => Notice::where('user_id', $this->leader->id)->where('kind', 'risk_high')->count()));
        $this->actingInOrg($this->leader, $this->org)->patchJson("/api/proyectos/PCL/riesgos/{$risk['id']}", ['status' => 'mitigando'])->assertOk();
        $this->postJson('/api/proyectos/PCL/riesgos', ['title' => 'x', 'probability' => 6, 'impact' => 1])->assertStatus(422);
    }

    public function test_other_org_and_other_project_cannot_reach_planning_data(): void
    {
        $this->postJson('/api/proyectos/PCL/dependencias', ['blocker' => 1, 'blocked' => 2])->assertCreated();
        $this->postJson('/api/proyectos/PCL/riesgos', ['title' => 'Riesgo de PCL', 'probability' => 2, 'impact' => 2])->assertCreated();
        $this->postJson('/api/tiempo', ['project' => 'PCL', 'worked_on' => today()->toDateString(), 'hours' => 1])->assertCreated();
        $this->postJson('/api/proyectos', ['name' => 'Otro', 'key' => 'OTR', 'template' => 'kanban', 'lifecycle' => 'agil', 'visibility' => 'privado'])->assertCreated();
        $dep = $this->asSystem(fn () => DB::table('issue_dependencies')->value('id'));
        $risk = $this->asSystem(fn () => DB::table('risks')->value('id'));
        $this->deleteJson("/api/proyectos/OTR/dependencias/{$dep}")->assertNotFound();
        $this->patchJson("/api/proyectos/OTR/riesgos/{$risk}", ['title' => 'cambiado'])->assertNotFound();

        $other = $this->makeOrg('andina');
        $outsider = $this->makeMember($other, 'revision');
        $entry = $this->asSystem(fn () => TimeEntry::value('id'));
        $this->actingInOrg($outsider, $other)->getJson('/api/proyectos/PCL/gantt')->assertNotFound();
        $this->getJson('/api/proyectos/PCL/riesgos')->assertNotFound();
        $this->patchJson("/api/tiempo/{$entry}", ['hours' => 5])->assertNotFound();
        $this->postJson('/api/tiempo', ['project' => 'PCL', 'worked_on' => today()->toDateString(), 'hours' => 1])->assertNotFound();
        $this->assertSame([], $this->getJson('/api/hoja-de-ruta')->json('data.rows'));
        app(OrgContext::class)->setOrg($other->id);
        foreach (['issue_dependencies', 'time_entries', 'risks', 'objectives', 'portfolios'] as $table) {
            $this->assertSame([], DB::select("select id from {$table}"), $table);
        }
    }

    private function project(): Project
    {
        return $this->asSystem(fn () => Project::where('org_id', $this->org->id)->where('key', 'PCL')->first());
    }

    private function type(): int
    {
        return $this->asSystem(fn () => IssueType::where('org_id', $this->org->id)->where('key', 'tarea')->value('id'));
    }

    private function addToProject(string $roleKey): User
    {
        $user = $this->makeMember($this->org, 'usuario');
        $role = $this->asSystem(fn () => Role::where('org_id', $this->org->id)->where('scope', 'project')->where('key', $roleKey)->value('id'));
        $this->actingInOrg($this->leader, $this->org)->postJson('/api/proyectos/PCL/equipo', ['email' => $user->email, 'role_id' => $role])->assertCreated();

        return $user;
    }
}

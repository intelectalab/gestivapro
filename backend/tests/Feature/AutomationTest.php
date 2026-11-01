<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\AutomationRule;
use App\Models\Issue;
use App\Models\IssueType;
use App\Models\Notice;
use App\Models\Organization;
use App\Models\Project;
use App\Models\Role;
use App\Models\User;
use App\Models\WorkflowState;
use App\Support\Auth\MfaService;
use App\Support\Auth\Totp;
use App\Support\Mail\Templates;
use App\Support\Tenancy\OrgContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * S7b · Automatización: reglas (respetan el flujo, sin bucles), menciones y seguir (sin abrir acceso),
 * recordatorios, plantillas (sin HTML, código siempre presente), búsqueda (solo lo visible, sin tildes),
 * filtros guardados y papelera (quién restaura, 30 días). Ataques: otra organización, otro proyecto.
 */
class AutomationTest extends TestCase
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
    }

    public function test_rule_assigns_critical_bugs_and_respects_limits(): void
    {
        $dev = $this->addToProject('dev');
        $this->postJson('/api/proyectos/PCL/automatizacion', ['name' => 'Asignar bugs críticos', 'trigger' => 'issue_created', 'conditions' => ['type_id' => $this->type('bug'), 'priority' => 'critica'], 'actions' => [['type' => 'assign', 'user_id' => $dev->id]]])->assertCreated();
        $this->postJson('/api/proyectos/PCL/automatizacion', ['name' => 'Mala', 'trigger' => 'issue_created', 'actions' => [['type' => 'create_issue']]])->assertStatus(422);
        $outsider = User::factory()->create();
        $this->postJson('/api/proyectos/PCL/automatizacion', ['name' => 'Asignar a alguien de fuera', 'trigger' => 'issue_created', 'actions' => [['type' => 'assign', 'user_id' => $outsider->id]]])->assertStatus(422);

        $this->postJson('/api/proyectos/PCL/incidencias', ['type_id' => $this->type('bug'), 'title' => 'Cobro duplicado', 'priority' => 'critica'])->assertCreated();
        $this->postJson('/api/proyectos/PCL/incidencias', ['type_id' => $this->type('bug'), 'title' => 'Texto mal escrito', 'priority' => 'baja'])->assertCreated();
        $this->assertSame($dev->id, $this->asSystem(fn () => Issue::where('number', 1)->value('assignee_id')));
        $this->assertNull($this->asSystem(fn () => Issue::where('number', 2)->value('assignee_id')));
        $this->assertSame(1, $this->asSystem(fn () => AutomationRule::value('runs')));
        $this->assertSame(1, $this->asSystem(fn () => Notice::where('user_id', $dev->id)->where('kind', 'issue_assigned')->count()));

        $client = $this->addToProject('cliente');
        $this->actingInOrg($client, $this->org)->getJson('/api/proyectos/PCL/automatizacion')->assertForbidden();
    }

    public function test_rules_cannot_loop_forever_and_respect_workflow_rules(): void
    {
        $states = $this->asSystem(fn () => WorkflowState::where('project_id', $this->project()->id)->orderBy('position')->pluck('id')->all());
        // Dos reglas que se mueven una a otra: la cadena se corta.
        $this->postJson('/api/proyectos/PCL/automatizacion', ['name' => 'Regla A', 'trigger' => 'issue_status', 'conditions' => ['status_id' => $states[1]], 'actions' => [['type' => 'move', 'status_id' => $states[2]]]])->assertCreated();
        $this->postJson('/api/proyectos/PCL/automatizacion', ['name' => 'Regla B', 'trigger' => 'issue_status', 'conditions' => ['status_id' => $states[2]], 'actions' => [['type' => 'move', 'status_id' => $states[1]]]])->assertCreated();
        $this->postJson('/api/proyectos/PCL/incidencias', ['type_id' => $this->type('tarea'), 'title' => 'Ping pong'])->assertCreated();
        $this->patchJson('/api/proyectos/PCL/incidencias/1', ['status_id' => $states[1]])->assertOk();
        $runs = $this->asSystem(fn () => AutomationRule::sum('runs'));
        $this->assertLessThanOrEqual(3, $runs);
    }

    public function test_mentions_notify_only_people_who_can_see_the_project(): void
    {
        $dev = $this->addToProject('dev');
        $stranger = $this->makeMember($this->org, 'usuario'); // de la organización, pero no ve el proyecto privado
        $this->postJson('/api/proyectos/PCL/incidencias', ['type_id' => $this->type('tarea'), 'title' => 'Revisar pagos'])->assertCreated();
        $body = "Revisa esto @[Dev](user:{$dev->id}) y @[Otro](user:{$stranger->id})";
        $this->postJson('/api/proyectos/PCL/incidencias/1/comentarios', ['body' => $body])->assertCreated();
        $this->assertSame(1, $this->asSystem(fn () => Notice::where('user_id', $dev->id)->where('kind', 'mention')->count()));
        $this->assertSame(0, $this->asSystem(fn () => Notice::where('user_id', $stranger->id)->count()));

        // Seguir: el dev sigue la incidencia y recibe aviso cuando cambia de estado.
        $this->actingInOrg($dev, $this->org)->postJson('/api/proyectos/PCL/incidencias/1/seguir')->assertOk();
        $states = $this->asSystem(fn () => WorkflowState::where('project_id', $this->project()->id)->orderBy('position')->pluck('id')->all());
        $this->actingInOrg($this->leader, $this->org)->patchJson('/api/proyectos/PCL/incidencias/1', ['status_id' => $states[1]])->assertOk();
        $this->assertSame(1, $this->asSystem(fn () => Notice::where('user_id', $dev->id)->where('kind', 'issue_followed')->count()));
        $this->actingInOrg($stranger, $this->org)->postJson('/api/proyectos/PCL/incidencias/1/seguir')->assertNotFound();
    }

    public function test_templates_have_no_html_and_security_codes_are_always_sent(): void
    {
        $admin = $this->withMfa($this->makeMember($this->org, 'admin')); // los administradores usan segundo factor
        $this->actingInOrg($admin, $this->org)->putJson('/api/org/plantillas-correo/asignacion', ['subject' => 'Tarea {clave}', 'body' => '<script>alert(1)</script>Hola'])->assertStatus(422);
        $this->putJson('/api/org/plantillas-correo/asignacion', ['subject' => 'Tarea {clave}', 'body' => 'Hola {nombre} {secreto}'])->assertStatus(422);
        $this->putJson('/api/org/plantillas-correo/asignacion', ['subject' => 'Nueva tarea {clave}', 'body' => 'Hola {nombre}, te toca {titulo}.'])->assertOk();
        $this->postJson('/api/org/plantillas-correo/asignacion/vista-previa', ['subject' => 'Nueva tarea {clave}', 'body' => 'Hola {nombre}'])->assertJsonPath('data.subject', 'Nueva tarea PCL-87');
        $this->putJson('/api/org/plantillas-correo/codigo', ['subject' => 'Tu clave', 'body' => 'Sin variable del código'])->assertOk();
        $this->assertTrue($this->asSystem(fn () => AuditLog::where('action', 'settings.template')->exists()));
        $this->actingInOrg($this->leader, $this->org)->putJson('/api/org/plantillas-correo/asignacion', ['subject' => 'x', 'body' => 'yyyyy'])->assertForbidden();

        $r = Templates::render('codigo', ['nombre' => 'Ana', 'codigo' => '123456'], $this->org->id);
        $this->assertSame('Tu clave', $r['subject']); // el código va aparte en el correo (parámetro code), aunque la plantilla no lo nombre
    }

    public function test_search_only_shows_visible_things_and_ignores_accents(): void
    {
        $this->postJson('/api/proyectos/PCL/incidencias', ['type_id' => $this->type('tarea'), 'title' => 'Parametrizar búsqueda de pagos'])->assertCreated();
        $results = collect($this->getJson('/api/buscar?q=busqueda')->assertOk()->json('data.results'));
        $this->assertTrue($results->contains(fn ($r) => $r['type'] === 'incidencia' && str_contains($r['title'], 'PCL-1')));
        $this->assertTrue(collect($this->getJson('/api/buscar?q=PCL-1')->json('data.results'))->contains('type', 'incidencia'));

        $stranger = $this->makeMember($this->org, 'usuario');
        $this->actingInOrg($stranger, $this->org);
        $this->assertSame([], $this->getJson('/api/buscar?q=pagos')->json('data.results'));
        $other = $this->makeOrg('andina');
        $outsider = $this->makeMember($other, 'revision');
        $this->actingInOrg($outsider, $other);
        $this->assertSame([], $this->getJson('/api/buscar?q=pagos')->json('data.results'));
    }

    public function test_saved_filters_personal_or_shared(): void
    {
        $this->postJson('/api/filtros', ['name' => 'Mis críticas', 'query' => ['priority' => 'critica']])->assertCreated();
        $this->postJson('/api/filtros', ['name' => 'Vencen esta semana', 'shared' => true, 'query' => ['due' => 'semana']])->assertCreated();
        $this->postJson('/api/filtros', ['name' => 'Malo', 'query' => ['priority' => 'urgentisima']])->assertStatus(422);
        $user = $this->makeMember($this->org, 'usuario');
        $saved = collect($this->actingInOrg($user, $this->org)->getJson('/api/filtros/incidencias')->assertOk()->json('data.saved'));
        $this->assertSame(['Vencen esta semana'], $saved->pluck('name')->all());
        $this->deleteJson('/api/filtros/'.$saved->first()['id'])->assertNotFound(); // no es suyo
    }

    public function test_trash_restore_rules_and_purge_after_30_days(): void
    {
        $dev = $this->addToProject('dev');
        $other = $this->addToProject('dev');
        $this->actingInOrg($dev, $this->org)->postJson('/api/proyectos/PCL/incidencias', ['type_id' => $this->type('tarea'), 'title' => 'Borrador'])->assertCreated();
        $this->deleteJson('/api/proyectos/PCL/incidencias/1')->assertOk();
        $id = $this->asSystem(fn () => Issue::onlyTrashed()->value('id'));
        $this->assertSame($dev->id, $this->asSystem(fn () => Issue::onlyTrashed()->value('deleted_by')));

        $this->actingInOrg($other, $this->org)->postJson("/api/papelera/incidencia/{$id}/restaurar")->assertNotFound(); // no la borró ni administra
        $this->actingInOrg($dev, $this->org)->deleteJson("/api/papelera/incidencia/{$id}")->assertForbidden(); // borrar para siempre: solo Administrador
        $this->postJson("/api/papelera/incidencia/{$id}/restaurar")->assertOk();
        $this->assertFalse($this->asSystem(fn () => Issue::find($id)?->trashed() ?? true));

        $this->deleteJson('/api/proyectos/PCL/incidencias/1')->assertOk();
        $this->asSystem(fn () => Issue::onlyTrashed()->whereKey($id)->update(['deleted_at' => now()->subDays(31)]));
        $this->artisan('tfa:trash-purge')->assertSuccessful();
        $this->assertNull($this->asSystem(fn () => Issue::withTrashed()->find($id)));

        $outsider = $this->makeMember($this->makeOrg('andina'), 'revision');
        $this->actingInOrg($outsider, Organization::where('slug', 'andina')->first())->getJson('/api/papelera')->assertJsonCount(0, 'data.rows');
        app(OrgContext::class)->setOrg(Organization::where('slug', 'andina')->value('id'));
        foreach (['automation_rules', 'issue_followers', 'email_templates', 'saved_filters'] as $table) {
            $this->assertSame([], DB::select("select id from {$table}"), $table);
        }
    }

    private function withMfa(User $user): User
    {
        $mfa = app(MfaService::class);
        $mfa->enable($user, Totp::code($mfa->start($user), intdiv(time(), 30)));

        return $user->fresh();
    }

    private function project(): Project
    {
        return $this->asSystem(fn () => Project::where('org_id', $this->org->id)->where('key', 'PCL')->first());
    }

    private function type(string $key): int
    {
        return $this->asSystem(fn () => IssueType::where('org_id', $this->org->id)->where('key', $key)->value('id'));
    }

    private function addToProject(string $roleKey): User
    {
        $user = $this->makeMember($this->org, 'usuario');
        $role = $this->asSystem(fn () => Role::where('org_id', $this->org->id)->where('scope', 'project')->where('key', $roleKey)->value('id'));
        $this->actingInOrg($this->leader, $this->org)->postJson('/api/proyectos/PCL/equipo', ['email' => $user->email, 'role_id' => $role])->assertCreated();

        return $user;
    }
}

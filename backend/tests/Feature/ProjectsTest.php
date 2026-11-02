<?php

namespace Tests\Feature;

use App\Mail\NoticeMail;
use App\Models\Invitation;
use App\Models\Issue;
use App\Models\IssueComment;
use App\Models\IssueType;
use App\Models\Label;
use App\Models\Organization;
use App\Models\Project;
use App\Models\ProjectMember;
use App\Models\Role;
use App\Models\Sprint;
use App\Models\User;
use App\Models\WorkflowState;
use App\Support\Tenancy\OrgContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * Proyectos e incidencias: separación entre organizaciones y entre proyectos, permisos por rol de
 * proyecto, reglas del flujo (quién mueve, límite, aprobación, criterios), sprints, plantillas e invitaciones.
 */
class ProjectsTest extends TestCase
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
        $this->actingInOrg($this->leader, $this->org)->postJson('/api/proyectos', $this->newProject('PCL'))->assertCreated();
    }

    // ---------- Separación ----------

    public function test_another_organization_cannot_see_a_project_even_with_the_same_key(): void
    {
        $other = $this->makeOrg('andina');
        $outsider = $this->makeMember($other, 'lider_proyectos');
        $this->actingInOrg($outsider, $other)->postJson('/api/proyectos', $this->newProject('PCL'))->assertCreated();
        $this->issue('PCL', 'Tarea secreta de GSC', $this->leader);

        $this->actingInOrg($outsider, $other)->getJson('/api/proyectos/PCL/incidencias')->assertOk()->assertJsonCount(0, 'data.issues');
        $this->getJson('/api/proyectos/PCL/incidencias/1')->assertNotFound();
        $this->assertSame(2, $this->asSystem(fn () => Project::where('key', 'PCL')->count()));
    }

    public function test_the_database_blocks_reading_issues_of_another_organization(): void
    {
        $other = $this->makeOrg('andina');
        $this->issue('PCL', 'Secreto', $this->leader);

        app(OrgContext::class)->setOrg($other->id);
        $this->assertSame([], \DB::select('select id from issues'));
    }

    public function test_a_private_project_is_invisible_to_non_members(): void
    {
        $stranger = $this->makeMember($this->org, 'usuario');

        $this->actingInOrg($stranger, $this->org)->getJson('/api/proyectos')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/proyectos/PCL')->assertNotFound();
        $this->getJson('/api/proyectos/PCL/actividad')->assertNotFound();
        $this->postJson('/api/proyectos/PCL/incidencias', ['type_id' => $this->typeId('tarea'), 'title' => 'Intruso'])->assertNotFound();
    }

    public function test_an_organization_wide_project_can_be_seen_but_not_changed_by_non_members(): void
    {
        $this->putJson('/api/proyectos/PCL', ['visibility' => 'organizacion'])->assertOk();
        $stranger = $this->makeMember($this->org, 'usuario');

        $this->actingInOrg($stranger, $this->org)->getJson('/api/proyectos/PCL')->assertOk()->assertJsonPath('data.permissions', ['view']);
        $this->postJson('/api/proyectos/PCL/incidencias', ['type_id' => $this->typeId('tarea'), 'title' => 'Intruso'])->assertForbidden();
    }

    public function test_the_review_area_sees_private_projects_but_cannot_edit_them(): void
    {
        $reviewer = $this->makeMember($this->org, 'revision');
        $this->issue('PCL', 'Algo', $this->leader);

        $this->actingInOrg($reviewer, $this->org)->getJson('/api/proyectos/PCL')->assertOk();
        $this->patchJson('/api/proyectos/PCL/incidencias/1', ['title' => 'Cambiado'])->assertForbidden();
        $this->postJson('/api/proyectos/PCL/incidencias/1/comentarios', ['body' => 'Revisado'])->assertCreated();
    }

    public function test_the_project_list_shows_progress(): void
    {
        $this->issue('PCL', 'Uno', $this->leader);
        $this->issue('PCL', 'Dos', $this->leader);
        $this->asSystem(fn () => Issue::where('number', 1)->update(['status_id' => $this->state('Hecho')]));

        $this->getJson('/api/proyectos')->assertOk()->assertJsonPath('data.0.key', 'PCL')->assertJsonPath('data.0.progress', 50);
    }

    // ---------- Permisos por rol de proyecto ----------

    public function test_only_organization_roles_with_permission_create_projects(): void
    {
        $user = $this->makeMember($this->org, 'usuario');

        $this->actingInOrg($user, $this->org)->postJson('/api/proyectos', $this->newProject('ERP'))->assertForbidden();
    }

    public function test_a_client_can_comment_but_not_create_or_edit(): void
    {
        $client = $this->addToProject('PCL', 'cliente');
        $this->issue('PCL', 'Algo', $this->leader);

        $this->actingInOrg($client, $this->org)->postJson('/api/proyectos/PCL/incidencias', ['type_id' => $this->typeId('tarea'), 'title' => 'X'])->assertForbidden();
        $this->patchJson('/api/proyectos/PCL/incidencias/1', ['priority' => 'alta'])->assertForbidden();
        $this->postJson('/api/proyectos/PCL/incidencias/1/comentarios', ['body' => '¿Cuándo sale?'])->assertCreated();
    }

    public function test_nobody_can_edit_someone_elses_comment(): void
    {
        $dev = $this->addToProject('PCL', 'dev');
        $this->issue('PCL', 'Algo', $this->leader);
        $this->postJson('/api/proyectos/PCL/incidencias/1/comentarios', ['body' => 'Mío'])->assertCreated();
        $commentId = $this->asSystem(fn () => IssueComment::value('id'));

        $this->actingInOrg($dev, $this->org)->patchJson("/api/proyectos/PCL/incidencias/1/comentarios/{$commentId}", ['body' => 'Hackeado'])->assertForbidden();
    }

    public function test_related_records_must_belong_to_the_same_project(): void
    {
        $outsider = User::factory()->create();
        $this->actingInOrg($this->leader, $this->org)->postJson('/api/proyectos', $this->newProject('ERP'))->assertCreated();
        $erpLabel = $this->asSystem(fn () => Label::whereHas('project', fn ($q) => $q->where('key', 'ERP'))->value('id'));

        $this->postJson('/api/proyectos/PCL/incidencias', ['type_id' => $this->typeId('tarea'), 'title' => 'Prueba', 'assignee_id' => $outsider->id])->assertStatus(422)->assertJsonValidationErrors('assignee_id');
        $this->postJson('/api/proyectos/PCL/incidencias', ['type_id' => $this->typeId('tarea'), 'title' => 'Prueba', 'label_ids' => [$erpLabel]])->assertStatus(422)->assertJsonValidationErrors('label_ids');
    }

    // ---------- Reglas del flujo ----------

    public function test_a_developer_cannot_move_to_done_and_qa_needs_criteria(): void
    {
        $dev = $this->addToProject('PCL', 'dev');
        $qa = $this->addToProject('PCL', 'qa');
        $this->issue('PCL', 'Con criterios', $this->leader, ['acceptance_criteria' => [['text' => 'Usa parámetros', 'done' => false]]]);

        $this->actingInOrg($dev, $this->org)->patchJson('/api/proyectos/PCL/incidencias/1', ['status_id' => $this->state('Hecho')])
            ->assertStatus(422)->assertJsonPath('errors.status_id.0', 'Solo pueden mover a «Hecho»: Líder de proyecto, QA / Tester.');

        $this->actingInOrg($qa, $this->org)->patchJson('/api/proyectos/PCL/incidencias/1', ['status_id' => $this->state('Hecho')])
            ->assertStatus(422)->assertJsonPath('errors.status_id.0', 'Marca todos los criterios de aceptación antes de pasarla a «Hecho».');

        $this->patchJson('/api/proyectos/PCL/incidencias/1', ['acceptance_criteria' => [['text' => 'Usa parámetros', 'done' => true]]])->assertOk();
        $this->patchJson('/api/proyectos/PCL/incidencias/1', ['status_id' => $this->state('Hecho')])->assertOk();
        $this->patchJson('/api/proyectos/PCL/incidencias/1', ['title' => 'QA no edita el contenido'])->assertForbidden();
        $this->assertNotNull($this->asSystem(fn () => Issue::first()->resolved_at));
    }

    public function test_moving_from_code_review_to_done_requires_approval(): void
    {
        $dev = $this->addToProject('PCL', 'dev');
        $this->putJson('/api/proyectos/PCL/flujo', $this->workflowWith(['Hecho' => ['allowed_role_keys' => null]]))->assertOk();
        $this->issue('PCL', 'Revisar', $this->leader);
        $this->patchJson('/api/proyectos/PCL/incidencias/1', ['status_id' => $this->state('Revisión de código')])->assertOk();

        $this->actingInOrg($dev, $this->org)->patchJson('/api/proyectos/PCL/incidencias/1', ['status_id' => $this->state('Hecho')])
            ->assertStatus(422)->assertJsonPath('errors.status_id.0', fn (string $m) => str_contains($m, 'requiere aprobación'));
    }

    public function test_a_column_limit_is_respected(): void
    {
        $this->putJson('/api/proyectos/PCL/flujo', $this->workflowWith(['En progreso' => ['wip_limit' => 1]]))->assertOk();
        $this->issue('PCL', 'Uno', $this->leader);
        $this->issue('PCL', 'Dos', $this->leader);

        $this->patchJson('/api/proyectos/PCL/incidencias/1', ['status_id' => $this->state('En progreso')])->assertOk();
        $this->patchJson('/api/proyectos/PCL/incidencias/2', ['status_id' => $this->state('En progreso')])->assertStatus(422);
    }

    public function test_issue_numbers_are_sequential_and_never_reused(): void
    {
        $this->issue('PCL', 'Uno', $this->leader);
        $this->issue('PCL', 'Dos', $this->leader);
        $this->deleteJson('/api/proyectos/PCL/incidencias/2')->assertOk();

        $this->postJson('/api/proyectos/PCL/incidencias', ['type_id' => $this->typeId('tarea'), 'title' => 'Tres'])->assertCreated()->assertJsonPath('data.key', 'PCL-3');
        $this->getJson('/api/proyectos/PCL/incidencias/2')->assertNotFound();
    }

    public function test_an_archived_project_is_read_only(): void
    {
        $this->issue('PCL', 'Uno', $this->leader);
        $this->putJson('/api/proyectos/PCL', ['status' => 'archivado'])->assertOk();

        $this->postJson('/api/proyectos/PCL/incidencias', ['type_id' => $this->typeId('tarea'), 'title' => 'Nueva'])->assertForbidden();
        $this->patchJson('/api/proyectos/PCL/incidencias/1', ['title' => 'Cambio'])->assertForbidden();
        $this->putJson('/api/proyectos/PCL', ['name' => 'Otro nombre'])->assertStatus(422);
        $this->putJson('/api/proyectos/PCL', ['status' => 'activo'])->assertOk();
    }

    // ---------- Sprints, plantillas y equipo ----------

    public function test_only_one_sprint_is_active_and_closing_returns_unfinished_work_to_the_backlog(): void
    {
        $sprint1 = $this->sprintId('Sprint 1');
        $this->issue('PCL', 'Sin terminar', $this->leader, ['sprint_id' => $sprint1]);
        $this->postJson('/api/proyectos/PCL/sprints', [])->assertCreated();

        $this->patchJson("/api/proyectos/PCL/sprints/{$sprint1}", ['action' => 'start'])->assertOk();
        $this->patchJson('/api/proyectos/PCL/sprints/'.$this->sprintId('Sprint 2'), ['action' => 'start'])->assertStatus(422);
        $this->patchJson("/api/proyectos/PCL/sprints/{$sprint1}", ['action' => 'close'])->assertOk();

        $this->assertNull($this->asSystem(fn () => Issue::first()->sprint_id));
    }

    public function test_a_project_saved_as_template_creates_an_equal_project(): void
    {
        $this->issue('PCL', 'Historia base', $this->leader);
        $this->postJson('/api/proyectos/PCL/plantilla', ['name' => 'Base GSC', 'include_issues' => true])->assertCreated();
        $id = $this->getJson('/api/plantillas')->json('data.own.0.id');

        $this->postJson('/api/proyectos', ['template' => $id] + $this->newProject('NUE'))->assertCreated();

        $this->getJson('/api/proyectos/NUE')->assertJsonCount(4, 'data.states');
        $this->getJson('/api/proyectos/NUE/incidencias')->assertJsonPath('data.issues.0.title', 'Historia base');
    }

    public function test_inviting_someone_outside_the_organization_puts_them_in_the_project_when_they_accept(): void
    {
        $role = $this->asSystem(fn () => Role::where('org_id', $this->org->id)->where('key', 'cliente')->value('id'));
        $this->postJson('/api/proyectos/PCL/equipo', ['email' => 'gerente@pcl.test', 'role_id' => $role])->assertCreated();

        $token = null;
        Mail::assertSent(NoticeMail::class, function (NoticeMail $m) use (&$token) {
            return preg_match('#/invitacion/([A-Za-z0-9]{48})#', (string) $m->actionUrl, $x) && ($token = $x[1]);
        });
        $this->app['auth']->forgetGuards();
        $this->postJson("/api/invitaciones/{$token}", ['name' => 'Gerente PCL', 'password' => 'Mirador-de-Lima-2026', 'password_confirmation' => 'Mirador-de-Lima-2026'])->assertOk();

        $member = $this->asSystem(fn () => ProjectMember::whereHas('user', fn ($q) => $q->where('email', 'gerente@pcl.test'))->with('role')->first());
        $this->assertSame('cliente', $member->role->key);
        $this->assertSame(1, $this->asSystem(fn () => Invitation::count()));
    }

    public function test_my_work_lists_only_my_open_issues_in_projects_i_can_see(): void
    {
        $dev = $this->addToProject('PCL', 'dev');
        $this->issue('PCL', 'Para el dev', $this->leader, ['assignee_id' => $dev->id]);
        $this->issue('PCL', 'Para nadie', $this->leader);

        $this->actingInOrg($dev, $this->org)->getJson('/api/mi-trabajo')->assertOk()->assertJsonCount(1, 'data.issues')->assertJsonPath('data.issues.0.key', 'PCL-1')->assertJsonPath('data.counts.findings', 0);
    }

    // ---------- Ayudas ----------

    private function newProject(string $key): array
    {
        return ['name' => "Proyecto {$key}", 'key' => $key, 'template' => 'scrum', 'lifecycle' => 'agil', 'visibility' => 'privado'];
    }

    private function issue(string $key, string $title, User $as, array $extra = []): void
    {
        $this->actingInOrg($as, $this->org)->postJson("/api/proyectos/{$key}/incidencias", ['type_id' => $this->typeId('tarea'), 'title' => $title] + $extra)->assertCreated();
    }

    private function addToProject(string $key, string $roleKey): User
    {
        $user = $this->makeMember($this->org, 'usuario');
        $role = $this->asSystem(fn () => Role::where('org_id', $this->org->id)->where('key', $roleKey)->value('id'));
        $this->actingInOrg($this->leader, $this->org)->postJson("/api/proyectos/{$key}/equipo", ['email' => $user->email, 'role_id' => $role])->assertCreated();

        return $user;
    }

    private function typeId(string $key): int
    {
        return $this->asSystem(fn () => IssueType::where('org_id', $this->org->id)->where('key', $key)->value('id'));
    }

    private function state(string $name): int
    {
        return $this->asSystem(fn () => WorkflowState::whereHas('project', fn ($q) => $q->where('key', 'PCL')->where('org_id', $this->org->id))->where('name', $name)->value('id'));
    }

    private function sprintId(string $name): int
    {
        return $this->asSystem(fn () => Sprint::whereHas('project', fn ($q) => $q->where('key', 'PCL')->where('org_id', $this->org->id))->where('name', $name)->value('id'));
    }

    /** El flujo actual de PCL con algunos cambios por estado. */
    private function workflowWith(array $changes): array
    {
        $states = $this->actingInOrg($this->leader, $this->org)->getJson('/api/proyectos/PCL')->json('data.states');
        $names = array_column($states, 'name', 'id');
        $transitions = array_map(fn ($t) => ['from' => $t['from_state_id'] ? $names[$t['from_state_id']] : null, 'to' => $names[$t['to_state_id']], 'rule' => $t['rule']], $this->getJson('/api/proyectos/PCL')->json('data.transitions'));

        return [
            'states' => array_map(fn ($s) => array_merge(['id' => $s['id'], 'name' => $s['name'], 'category' => $s['category'], 'wip_limit' => $s['wip_limit'], 'allowed_role_keys' => $s['allowed_role_keys']], $changes[$s['name']] ?? []), $states),
            'transitions' => $transitions,
        ];
    }
}

<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Issue;
use App\Models\IssueType;
use App\Models\Organization;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * S32 y S33 · Cronograma: días hábiles y feriados (GAN-01), resúmenes e hitos (GAN-02), mover con vista previa, versión
 * de la fila y deshacer (GAN-03), dependencias con tipo y desfase y reprogramación (GAN-04), línea base (GAN-05) y
 * vistas guardadas y exportación (GAN-06).
 */
class GanttScheduleTest extends TestCase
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
        // 1: Login (lun 10 a mié 12 de agosto de 2026) · 2: Pagos (jue 13 a vie 14) · 3: Salida (hito)
        $this->issue('Login', ['start_on' => '2026-08-10', 'due_on' => '2026-08-12']);
        $this->issue('Pagos', ['start_on' => '2026-08-13', 'due_on' => '2026-08-14']);
        $this->issue('Salida', ['start_on' => '2026-08-17', 'due_on' => '2026-08-17']);
    }

    public function test_links_with_types_and_cycle_validation(): void
    {
        $this->postJson('/api/proyectos/PCL/gantt/enlaces', ['from' => 1, 'to' => 2, 'type' => 'FS', 'lag' => 0])->assertCreated();
        $this->postJson('/api/proyectos/PCL/gantt/enlaces', ['from' => 2, 'to' => 3, 'type' => 'SS', 'lag' => 1])->assertCreated();
        $this->postJson('/api/proyectos/PCL/gantt/enlaces', ['from' => 1, 'to' => 1])->assertStatus(422);
        $this->postJson('/api/proyectos/PCL/gantt/enlaces', ['from' => 1, 'to' => 2])->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'Ya existe'));
        $this->postJson('/api/proyectos/PCL/gantt/enlaces', ['from' => 3, 'to' => 1])->assertStatus(422)->assertJsonPath('message', 'Crearía un ciclo: Salida → Login → Pagos → Salida.');

        $g = $this->getJson('/api/proyectos/PCL/gantt')->assertOk();
        $deps = collect($g->json('data.dependencies'));
        $this->assertSame(['FS', 'SS'], $deps->pluck('type')->all());
        $this->assertSame(1, $deps[1]['lag']);
        $rows = collect($g->json('data.issues'))->keyBy('number');
        $this->assertSame(3, $rows[1]['workdays']);
        $this->assertTrue($rows[3]['critical']);
        $this->assertSame(1, $rows[1]['slack']); // Salida podía empezar un día antes (SS +1): Login tiene 1 día de holgura
        $this->assertSame(1, $rows[1]['row_version']);

        $id = $deps[1]['id'];
        $this->patchJson("/api/proyectos/PCL/gantt/enlaces/{$id}", ['type' => 'FF', 'lag' => -1])->assertOk();
        $this->assertSame('FF', collect($this->getJson('/api/proyectos/PCL/gantt')->json('data.dependencies'))->firstWhere('id', $id)['type']);
    }

    public function test_move_with_preview_cascade_version_check_undo_and_locked_successor(): void
    {
        $this->postJson('/api/proyectos/PCL/gantt/enlaces', ['from' => 1, 'to' => 2])->assertCreated();

        // Vista previa: atrasar Login 2 días hábiles (al viernes 14) mueve Pagos al lunes 17 y martes 18.
        $p = $this->postJson('/api/proyectos/PCL/gantt/vista-previa', ['number' => 1, 'start_on' => '2026-08-12', 'due_on' => '2026-08-14'])->assertOk();
        $this->assertSame(['2026-08-17', '2026-08-18'], $p->json('data.moves.0.to'));

        // Modo «avisar» sin confirmar: solo se mueve Login; Pagos queda pendiente.
        $r = $this->postJson('/api/proyectos/PCL/gantt/mover', ['number' => 1, 'start_on' => '2026-08-12', 'due_on' => '2026-08-14', 'row_version' => 1])->assertOk();
        $this->assertCount(1, $r->json('data.pending'));
        $this->assertSame('2026-08-13', $this->model(2)->start_on->toDateString());
        $this->assertSame(2, $this->model(1)->row_version);
        $this->assertTrue(collect($this->getJson('/api/proyectos/PCL/gantt')->json('data.dependencies'))->first()['conflict']);

        // Con la versión vieja: 409, no se guarda nada.
        $this->postJson('/api/proyectos/PCL/gantt/mover', ['number' => 1, 'start_on' => '2026-08-17', 'due_on' => '2026-08-19', 'row_version' => 1])->assertStatus(409)->assertJsonPath('conflict', true);

        // Deshacer vuelve a las fechas de antes.
        $this->postJson('/api/proyectos/PCL/gantt/deshacer', ['items' => $r->json('data.undo')])->assertOk();
        $this->assertSame('2026-08-10', $this->model(1)->start_on->toDateString());

        // Confirmando «Mover las siguientes»: se mueven las dos en una transacción.
        $this->postJson('/api/proyectos/PCL/gantt/mover', ['number' => 1, 'start_on' => '2026-08-12', 'due_on' => '2026-08-14', 'row_version' => 3, 'cascade' => true])->assertOk()->assertJsonCount(1, 'data.moved');
        $this->assertSame('2026-08-18', $this->model(2)->due_on->toDateString());

        // Con la fecha fijada, Pagos no se mueve y se informa el conflicto.
        $this->patchJson('/api/proyectos/PCL/gantt/tareas/2', ['date_locked' => true])->assertOk();
        $r = $this->postJson('/api/proyectos/PCL/gantt/mover', ['number' => 1, 'start_on' => '2026-08-17', 'due_on' => '2026-08-19', 'cascade' => true])->assertOk();
        $this->assertSame('fecha fijada', $r->json('data.conflicts.0.reason'));
        $this->assertSame('2026-08-17', $this->model(2)->start_on->toDateString());

        // La ficha de la incidencia comparte la misma versión de la fila.
        $v = $this->model(1)->row_version;
        $this->patchJson('/api/proyectos/PCL/incidencias/1', ['due_on' => '2026-08-20', 'row_version' => $v - 1])->assertStatus(409);
        $this->patchJson('/api/proyectos/PCL/incidencias/1', ['due_on' => '2026-08-20', 'row_version' => $v])->assertOk()->assertJsonPath('data.row_version', $v + 1);
    }

    public function test_summaries_milestones_holidays_and_project_calendar(): void
    {
        $parentId = $this->asSystem(fn () => Issue::where('number', 1)->whereHas('project', fn ($q) => $q->where('org_id', $this->org->id))->value('id'));
        $this->issue('Fase 1', ['start_on' => '2026-08-01', 'due_on' => '2026-08-30']);
        $this->asSystem(fn () => Issue::where('id', $parentId)->first()->forceFill(['parent_id' => Issue::where('number', 4)->whereHas('project', fn ($q) => $q->where('org_id', $this->org->id))->value('id')])->save());

        $this->patchJson('/api/proyectos/PCL/gantt/tareas/3', ['is_milestone' => true])->assertOk();
        $rows = collect($this->getJson('/api/proyectos/PCL/gantt')->json('data.issues'))->keyBy('number');
        $this->assertTrue($rows[4]['summary']);
        $this->assertSame(['2026-08-10', '2026-08-12'], [$rows[4]['start_on'], $rows[4]['due_on']]); // del 1 al 30 pasa a lo de su subtarea
        $this->assertTrue($rows[3]['milestone']);
        $this->assertSame(0, $rows[3]['workdays']);
        $this->postJson('/api/proyectos/PCL/gantt/mover', ['number' => 4, 'start_on' => '2026-08-03', 'due_on' => '2026-08-05'])->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'resumen'));

        // Un feriado propio del proyecto (martes 11) acorta Login a 2 días hábiles; el calendario lo sombrea.
        $this->putJson('/api/proyectos/PCL/gantt/calendario', ['scope' => 'proyecto', 'workdays' => [1, 2, 3, 4, 5], 'holidays' => [['date' => '2026-08-11', 'name' => 'Aniversario del cliente']]])->assertOk();
        $g = $this->getJson('/api/proyectos/PCL/gantt')->assertOk();
        $this->assertSame(2, collect($g->json('data.issues'))->firstWhere('number', 1)['workdays']);
        $this->assertSame('Aniversario del cliente', $g->json('data.calendar.holidays.2026-08-11'));
        $this->assertSame('Batalla de Junín', $g->json('data.calendar.holidays.2026-08-06'));
        $this->putJson('/api/proyectos/PCL/gantt/calendario', ['scope' => 'organizacion', 'workdays' => [1, 2, 3, 4, 5, 6]])->assertForbidden(); // el de toda la organización es del administrador
    }

    public function test_baseline_views_reschedule_mode_and_export(): void
    {
        $this->postJson('/api/proyectos/PCL/gantt/lineas-base', [])->assertCreated();
        $baseline = (int) $this->getJson('/api/proyectos/PCL/gantt')->json('data.baselines.0.id');
        $this->postJson('/api/proyectos/PCL/gantt/mover', ['number' => 2, 'start_on' => '2026-08-17', 'due_on' => '2026-08-18'])->assertOk();
        $this->issue('Nueva tarea', ['start_on' => '2026-08-20', 'due_on' => '2026-08-21']);
        $g = $this->getJson("/api/proyectos/PCL/gantt?linea_base={$baseline}")->assertOk();
        $rows = collect($g->json('data.issues'))->keyBy('number');
        $this->assertSame(2, $rows[2]['baseline']['deviation']);
        $this->assertSame('nueva', $rows[4]['baseline']);

        // Borrar la línea base exige motivo y queda en la bitácora.
        $this->deleteJson("/api/proyectos/PCL/gantt/lineas-base/{$baseline}")->assertStatus(422);
        $this->deleteJson("/api/proyectos/PCL/gantt/lineas-base/{$baseline}", ['reason' => 'Se replanificó con el cliente'])->assertOk();
        $this->assertTrue($this->asSystem(fn () => AuditLog::where('action', 'gantt.baseline_deleted')->exists()));

        // Vistas: la líder comparte; un desarrollador guarda la suya pero no puede compartir.
        $this->postJson('/api/proyectos/PCL/gantt/vistas', ['name' => 'Solo críticas', 'shared' => true, 'config' => ['scale' => 'semana', 'critical' => true]])->assertCreated();
        $dev = $this->addToProject('dev');
        $this->actingInOrg($dev, $this->org)->postJson('/api/proyectos/PCL/gantt/vistas', ['name' => 'Mía', 'shared' => true, 'config' => ['scale' => 'mes']])->assertForbidden();
        $mine = (int) $this->postJson('/api/proyectos/PCL/gantt/vistas', ['name' => 'Mía', 'config' => ['scale' => 'mes']])->assertCreated()->json('data.id');
        $views = collect($this->getJson('/api/proyectos/PCL/gantt')->json('data.views'));
        $this->assertSame(['Mía', 'Solo críticas'], $views->pluck('name')->all());
        $this->assertFalse($this->getJson('/api/proyectos/PCL/gantt')->json('data.can.baseline'));
        $this->postJson('/api/proyectos/PCL/gantt/lineas-base', [])->assertForbidden();
        $this->actingInOrg($this->leader, $this->org)->deleteJson("/api/proyectos/PCL/gantt/vistas/{$mine}")->assertNotFound(); // la vista personal de otro no se ve

        // Modo automático: las sucesoras se mueven solas.
        $this->postJson('/api/proyectos/PCL/gantt/enlaces', ['from' => 1, 'to' => 2])->assertCreated();
        $this->putJson('/api/proyectos/PCL/gantt/reprogramacion', ['mode' => 'automatico'])->assertOk();
        $this->postJson('/api/proyectos/PCL/gantt/mover', ['number' => 1, 'start_on' => '2026-08-17', 'due_on' => '2026-08-19'])->assertOk()->assertJsonCount(1, 'data.moved');
        $this->assertSame('2026-08-20', $this->model(2)->start_on->toDateString());

        // Quien no tiene «Editar todas» mueve su tarea, pero no arrastra las de otros.
        $qa = $this->addToProject('qa');
        $this->asSystem(fn () => Issue::whereHas('project', fn ($q) => $q->where('org_id', $this->org->id))->where('number', 1)->first()->forceFill(['assignee_id' => $qa->id])->save());
        $before = $this->model(2)->start_on->toDateString();
        $r = $this->actingInOrg($qa, $this->org)->postJson('/api/proyectos/PCL/gantt/mover', ['number' => 1, 'start_on' => '2026-08-24', 'due_on' => '2026-08-26', 'cascade' => true]);
        if ($r->status() === 200) {
            $this->assertSame([], $r->json('data.moved'));
            $this->assertSame($before, $this->model(2)->start_on->toDateString());
        } else {
            $r->assertForbidden();
        }
        $this->actingInOrg($this->leader, $this->org);

        $csv = $this->get('/api/proyectos/PCL/gantt/exportar?formato=csv')->assertOk();
        $this->assertStringContainsString('Predecesoras', $csv->getContent());
        $this->assertStringContainsString('PCL-1 FS', $csv->getContent());
        $this->get('/api/proyectos/PCL/gantt/exportar?formato=xlsx')->assertOk()->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');

        $other = $this->makeOrg('otra', 'Otra');
        $outsider = $this->makeMember($other, 'lider_proyectos');
        $this->actingInOrg($outsider, $other)->getJson('/api/proyectos/PCL/gantt')->assertNotFound();
    }

    private function issue(string $title, array $extra = []): void
    {
        $this->actingInOrg($this->leader, $this->org)->postJson('/api/proyectos/PCL/incidencias', $extra + ['type_id' => $this->typeId('tarea'), 'title' => $title])->assertCreated();
    }

    private function model(int $number): Issue
    {
        return $this->asSystem(fn () => Issue::whereHas('project', fn ($q) => $q->where('key', 'PCL')->where('org_id', $this->org->id))->where('number', $number)->firstOrFail());
    }

    private function typeId(string $key): int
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

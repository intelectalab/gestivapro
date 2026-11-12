<?php

namespace Tests\Feature;

use App\Models\Issue;
use App\Models\IssueType;
use App\Models\Label;
use App\Models\Organization;
use App\Models\User;
use App\Models\WorkflowState;
use App\Support\Audit\AuditLogger;
use App\Support\Auth\MfaService;
use App\Support\Auth\Totp;
use App\Support\Tenancy\OrgContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * S33 · Pantallas (kit 1.8, UX-02 y UX-03): Dashboard con periodo, tendencia, «Requiere atención» y bloques que cada
 * persona ordena; acciones en lote con vista previa; definición de cada reporte.
 */
class ScreensUpgradeTest extends TestCase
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
        foreach (['Login', 'Pagos', 'Reportes'] as $n => $title) {
            $this->postJson('/api/proyectos/PCL/incidencias', ['type_id' => $this->typeId(), 'title' => $title, 'due_on' => now()->subDays(3 - $n)->toDateString()])->assertCreated();
        }
    }

    public function test_dashboard_periods_trends_attention_and_widget_preferences(): void
    {
        $this->postJson('/api/proyectos/PCL/dependencias', ['blocker' => 1, 'blocked' => 2])->assertCreated();
        $home = $this->getJson('/api/inicio?periodo=7')->assertOk();
        $this->assertSame('7', $home->json('data.period'));
        $this->assertTrue($home->json('data.trends.ok'));
        $created = collect($home->json('data.trends.data.items'))->firstWhere('key', 'created');
        $this->assertSame(3, $created['value']);
        $this->assertSame(3, $created['delta']);
        $this->assertNotEmpty($created['how']);
        $this->assertCount(3, $home->json('data.attention.data.overdue'));
        $this->assertSame('PCL-2 Pagos', $home->json('data.attention.data.blocked.0.title'));
        $this->assertSame(['metrics', 'trends', 'attention', 'projects'], $home->json('data.prefs.order'));

        $this->putJson('/api/inicio/preferencias', ['order' => ['attention', 'metrics', 'trends', 'projects'], 'hidden' => ['projects'], 'period' => '90'])->assertOk();
        $this->putJson('/api/inicio/preferencias', ['hidden' => ['otra']])->assertStatus(422);
        $home = $this->getJson('/api/inicio')->assertOk();
        $this->assertSame('attention', $home->json('data.prefs.order.0'));
        $this->assertSame(['projects'], $home->json('data.prefs.hidden'));
        $this->assertSame('90', $home->json('data.period'));
    }

    public function test_bulk_actions_preview_then_apply_with_the_same_rules(): void
    {
        $label = (int) $this->asSystem(fn () => Label::where('org_id', $this->org->id)->value('id'));
        $this->patchJson('/api/proyectos/PCL/incidencias/1', ['label_ids' => [$label]])->assertOk();

        $p = $this->postJson('/api/proyectos/PCL/incidencias/lote', ['numbers' => [1, 2, 3], 'action' => 'label', 'value' => $label, 'preview' => true])->assertOk();
        $this->assertSame(['selected' => 3, 'changing' => 2, 'keys' => ['PCL-2', 'PCL-3']], $p->json('data'));
        $this->postJson('/api/proyectos/PCL/incidencias/lote', ['numbers' => [1, 2, 3], 'action' => 'label', 'value' => $label])->assertOk()->assertJsonCount(2, 'data.done');

        $this->postJson('/api/proyectos/PCL/incidencias/lote', ['numbers' => [1, 2], 'action' => 'assign', 'value' => $this->leader->id])->assertOk();
        $this->assertSame(2, $this->asSystem(fn () => Issue::where('assignee_id', $this->leader->id)->count()));
        $this->postJson('/api/proyectos/PCL/incidencias/lote', ['numbers' => [1], 'action' => 'status'])->assertStatus(422);

        $done = $this->asSystem(fn () => WorkflowState::whereHas('project', fn ($q) => $q->where('key', 'PCL'))->where('category', 'terminado')->value('id'));
        $r = $this->postJson('/api/proyectos/PCL/incidencias/lote', ['numbers' => [1, 2, 3], 'action' => 'status', 'value' => $done])->assertOk();
        $this->assertSame(3, count($r->json('data.done')) + count($r->json('data.failed')));

        // Un desarrollador sin «Editar todas» no puede; otra organización no ve el proyecto.
        $other = $this->makeOrg('otra', 'Otra');
        $this->actingInOrg($this->makeMember($other, 'lider_proyectos'), $other)->postJson('/api/proyectos/PCL/incidencias/lote', ['numbers' => [1], 'action' => 'assign', 'value' => null])->assertNotFound();
    }

    public function test_reports_explain_how_each_indicator_is_calculated(): void
    {
        $r = $this->getJson('/api/reportes/avance')->assertOk();
        $this->assertStringContainsString('terminado', implode(' ', $r->json('data.how')));
    }

    public function test_audit_log_filters_export_and_never_names_the_superadmin(): void
    {
        $admin = $this->withMfa($this->makeMember($this->org, 'admin'));
        $super = $this->makeMember($this->org, 'admin');
        $this->asSystem(fn () => $super->forceFill(['is_platform_admin' => true])->save());
        $this->actingInOrg($super, $this->org);
        app(OrgContext::class)->runForOrg($this->org->id, fn () => app(AuditLogger::class)->record('settings.update', 'Cambió el plazo de corrección'));
        $this->actingInOrg($admin, $this->org);
        app(OrgContext::class)->runForOrg($this->org->id, fn () => app(AuditLogger::class)->record('member.update', 'Cambió el acceso de alguien'));

        $all = $this->getJson('/api/org/bitacora')->assertOk();
        $this->assertContains('Superadministrador', collect($all->json('data'))->pluck('user')->all());
        $this->assertNotContains($super->getRawOriginal('name'), collect($all->json('data'))->pluck('user')->all());
        $this->assertNotContains($super->id, collect($all->json('filters.users'))->pluck('id')->all());
        $this->assertNull(collect($all->json('data'))->firstWhere('user', 'Superadministrador')['ip']);

        $this->assertSame(['Cambió el acceso de alguien'], collect($this->getJson('/api/org/bitacora?modulo=member')->json('data'))->pluck('summary')->all());
        $this->assertCount(0, $this->getJson('/api/org/bitacora?desde='.now()->addDay()->toDateString())->json('data'));
        $this->getJson('/api/org/bitacora?modulo=otro')->assertStatus(422);

        $csv = $this->get('/api/org/bitacora/exportar?modulo=settings')->assertOk()->getContent();
        $this->assertStringContainsString('Huella anterior', $csv);
        $this->assertStringContainsString('Superadministrador', $csv);
        $this->assertStringNotContainsString($super->getRawOriginal('name'), $csv);

        // Sin «Ver la bitácora», no.
        $this->actingInOrg($this->leader, $this->org)->get('/api/org/bitacora/exportar')->assertForbidden();
    }

    private function withMfa(User $user): User
    {
        $mfa = app(MfaService::class);
        $mfa->enable($user, Totp::code($mfa->start($user), intdiv(time(), 30)));

        return $user->fresh();
    }

    private function typeId(): int
    {
        return $this->asSystem(fn () => IssueType::where('org_id', $this->org->id)->where('key', 'tarea')->value('id'));
    }
}

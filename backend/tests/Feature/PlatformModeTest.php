<?php

namespace Tests\Feature;

use App\Models\BillingPayment;
use App\Models\Organization;
use App\Models\User;
use App\Support\Auth\MfaService;
use App\Support\Auth\Totp;
use App\Support\Ops\PlatformMode;
use App\Support\Organizations\OrgSettings;
use App\Support\Tenancy\OrgContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * S46 (OPI-01) · Modo interno: el superadministrador lo enciende con su segundo factor, lo comercial responde 404
 * aunque se llame directo, nadie queda en solo lectura ni paga, y al volver a SaaS todo aparece igual (RN-238).
 */
class PlatformModeTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<string> */
    private array $recovery = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ThrottleRequests::class);
    }

    public function test_by_default_nothing_changes_and_only_the_superadmin_with_mfa_switches_the_mode(): void
    {
        $this->assertSame('saas', PlatformMode::mode());
        $this->getJson('/api/registro')->assertOk();

        $org = $this->makeOrg('andina');
        $admin = $this->makeMember($org, 'admin');
        $this->actingInOrg($admin, $org)->getJson('/api/plataforma/general')->assertForbidden();
        $this->putJson('/api/plataforma/general', ['mode' => 'interna', 'code' => '000000'])->assertForbidden();

        $super = $this->superadmin();
        $this->actingAs($super)->getJson('/api/plataforma/general')->assertOk()->assertJsonPath('data.mode', 'saas');
        $this->putJson('/api/plataforma/general', ['mode' => 'interna'])->assertStatus(422)->assertJsonValidationErrors('code');
        $this->putJson('/api/plataforma/general', ['mode' => 'interna', 'code' => '000000'])->assertStatus(422)->assertJsonValidationErrors('code');
        $this->putJson('/api/plataforma/general', ['mode' => 'otro', 'code' => $this->code()])->assertStatus(422)->assertJsonValidationErrors('mode');
        $this->assertSame('saas', PlatformMode::mode());

        $this->putJson('/api/plataforma/general', ['mode' => 'interna', 'code' => $this->code()])->assertOk()->assertJsonPath('data.mode', 'interna');
        $this->assertSame('interna', PlatformMode::mode());
        $this->assertTrue($this->asSystem(fn () => DB::table('audit_logs')->where('action', 'platform.mode')->exists()));
        $this->assertTrue($this->asSystem(fn () => DB::table('audit_logs')->where('action', 'platform.mode_mfa_failed')->exists()));
    }

    public function test_internal_mode_hides_commercial_routes_with_404_and_keeps_their_data(): void
    {
        $org = $this->makeOrg('andina');
        $org->forceFill(['billing_state' => 'vencida', 'plan_key' => 'basico'])->save();
        $admin = $this->readyAdmin($org);
        $payment = $this->asSystem(fn () => BillingPayment::forceCreate(['org_id' => $org->id, 'kind' => 'transferencia', 'plan_key' => 'basico', 'plan_name' => 'Básico', 'cycle' => 'mensual', 'method' => 'transferencia', 'status' => 'pendiente', 'amount' => 99]));
        $super = $this->superadmin();

        // En SaaS la cuenta vencida está en solo lectura y «Plan y pagos» responde.
        $this->actingInOrg($admin, $org)->getJson('/api/plan')->assertOk();
        $this->postJson('/api/proyectos', ['key' => 'ANDI', 'name' => 'Andina', 'template' => 'scrum', 'lifecycle' => 'agil', 'visibility' => 'privado'])->assertStatus(423);

        PlatformMode::set('interna', $super->id);

        // Lo comercial responde 404 aunque se llame directo.
        $this->actingInOrg($admin, $org)->getJson('/api/plan')->assertNotFound();
        $this->postJson('/api/plan/pagar', ['plan' => 'basico'])->assertNotFound();
        $this->getJson('/api/registro')->assertNotFound();
        $this->postJson('/api/registro', [])->assertNotFound();
        $this->postJson('/api/registro/confirmar', ['token' => 'x'])->assertNotFound();
        $this->postJson('/api/pagos/mercadopago/aviso', [])->assertNotFound();
        $this->actingAs($super)->getJson('/api/plataforma/negocio')->assertNotFound();
        $this->getJson('/api/plataforma/cobros')->assertNotFound();
        $this->putJson('/api/plataforma/registro', ['enabled' => true])->assertNotFound();
        $this->postJson('/api/plataforma/textos-legales', [])->assertNotFound();
        $this->postJson("/api/plataforma/pagos/{$payment->id}/confirmar", [])->assertNotFound();
        $this->putJson('/api/plataforma/cobros/mercadopago', [])->assertNotFound();
        // Lo que no es comercial sigue: correo, organizaciones y la propia pantalla del modo.
        $this->getJson('/api/plataforma/correo')->assertOk();
        $this->getJson('/api/plataforma/organizaciones')->assertOk()->assertJsonFragment(['plan' => 'Uso interno']);

        // Nadie queda en solo lectura ni con límites, y «Plan y pagos» no aparece.
        $this->actingInOrg($admin, $org)->postJson('/api/proyectos', ['key' => 'ANDI', 'name' => 'Andina', 'template' => 'scrum', 'lifecycle' => 'agil', 'visibility' => 'privado'])->assertCreated();
        $look = $this->getJson('/api/apariencia')->assertOk();
        $look->assertJsonPath('data.platform_mode', 'interna')->assertJsonPath('data.modules.billing', false)->assertJsonPath('data.plan.read_only', false);

        // Los cobros programados no hacen nada y lo dicen.
        $this->artisan('tfa:billing-daily')->expectsOutputToContain('Modo interno: no se cobra nada')->assertSuccessful();
        $this->artisan('tfa:billing-invoices')->expectsOutputToContain('Modo interno: no se cobra nada')->assertSuccessful();
        $this->assertSame('vencida', $org->fresh()->billing_state, 'los datos de cobro no se tocan');

        // Una cuenta que su cliente cerró sigue en solo lectura también en uso interno.
        $org->forceFill(['billing_state' => 'cerrada'])->save();
        $this->actingInOrg($admin, $org)->postJson('/api/proyectos', ['key' => 'OTRO', 'name' => 'Otro', 'template' => 'scrum', 'lifecycle' => 'agil', 'visibility' => 'privado'])->assertStatus(423);
        $org->forceFill(['billing_state' => 'vencida'])->save();

        // Al volver a SaaS todo aparece igual.
        PlatformMode::set('saas', $super->id);
        $this->assertTrue($this->asSystem(fn () => BillingPayment::whereKey($payment->id)->exists()));
        $this->actingInOrg($admin, $org)->getJson('/api/plan')->assertOk()->assertJsonPath('data.read_only', true);
        $this->actingAs($super)->getJson('/api/plataforma/negocio')->assertOk();
    }

    public function test_switching_to_internal_turns_billing_module_off_in_internal_orgs_and_the_command_works(): void
    {
        $gsc = $this->makeOrg('gsc-int', 'Interna', 'interna');
        $super = $this->superadmin();
        $this->actingAs($super)->putJson('/api/plataforma/general', ['mode' => 'interna', 'code' => $this->code()])->assertOk();
        $billing = app(OrgContext::class)->runForOrg($gsc->id, fn () => app(OrgSettings::class)->get('modules')['billing']);
        $this->assertFalse($billing);

        $this->artisan('tfa:modo-plataforma')->expectsOutputToContain('Uso interno')->assertSuccessful();
        $this->artisan('tfa:modo-plataforma otro')->assertFailed();
        $this->artisan('tfa:modo-plataforma saas')->assertSuccessful();
        $this->assertSame('saas', PlatformMode::mode());
        $this->assertSame(2, $this->asSystem(fn () => DB::table('audit_logs')->where('action', 'platform.mode')->count()));
    }

    private function superadmin(): User
    {
        $user = User::factory()->create(['is_platform_admin' => true]);
        $mfa = app(MfaService::class);
        $this->recovery = $mfa->enable($user, Totp::code($mfa->start($user), intdiv(time(), 30))) ?? [];

        return $user->fresh();
    }

    /** Los administradores necesitan el segundo factor para usar la cuenta (S1). */
    private function readyAdmin(Organization $org): User
    {
        $user = $this->makeMember($org, 'admin');
        $mfa = app(MfaService::class);
        $mfa->enable($user, Totp::code($mfa->start($user), intdiv(time(), 30)));

        return $user->fresh();
    }

    private function code(): string
    {
        return array_shift($this->recovery);
    }
}

<?php

namespace Tests\Feature;

use App\Mail\NoticeMail;
use App\Models\BillingInvoice;
use App\Models\BillingPayment;
use App\Models\Organization;
use App\Models\OrgConsent;
use App\Models\Plan;
use App\Models\Role;
use App\Models\Signup;
use App\Models\User;
use App\Support\Auth\MfaService;
use App\Support\Auth\Totp;
use App\Support\Billing\BillingConfig;
use App\Support\Billing\Signups;
use App\Support\Organizations\ProvisionOrganization;
use App\Support\Tenancy\OrgContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * S14 · Venta del SaaS: registro público, prueba de 14 días, planes y límites, solo lectura, cobro con
 * Mercado Pago (simulado), comprobantes con Mifact (simulado), transferencias, devoluciones, cierre,
 * exportación y borrado. Ataques: otra organización, rol sin permiso, avisos sin firma, montos cambiados,
 * robots en el registro.
 */
class BillingTest extends TestCase
{
    use RefreshDatabase;

    private const MP = 'https://api.mercadopago.com';

    private const MIFACT = 'https://mifact.test/api/invoiceService.svc/';

    private const SECRET = 'clave-de-avisos-de-prueba';

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Storage::fake('local');
        // Las cuentas se conectan como lo haría el superadministrador (cifradas en la base).
        BillingConfig::save(BillingConfig::MP, ['enabled' => true, 'access_token' => 'TEST-123', 'webhook_secret' => self::SECRET], null);
        BillingConfig::save(BillingConfig::MIFACT, ['enabled' => true, 'token' => 'token-mifact-prueba', 'base_url' => self::MIFACT, 'issuer_ruc' => '20100100101', 'issuer_name' => 'Sello de Software SAC', 'issuer_address' => 'Lima'], null);
    }

    // ───────────────────────── Registro y prueba ─────────────────────────

    public function test_signup_is_closed_by_default_and_validates_ruc_spam_and_legal_texts(): void
    {
        // El límite de 5 registros por hora por IP se quita aquí para probar cada validación.
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->getJson('/api/registro')->assertOk()->assertJsonPath('data.enabled', false);
        $this->postJson('/api/registro', $this->signupData())->assertNotFound();

        Signups::setEnabled(true, $this->superadmin()->id);
        $form = $this->getJson('/api/registro')->assertOk()->assertJsonPath('data.enabled', true)->assertJsonCount(3, 'data.legal');

        // Robots: campo trampa, sello alterado y envío demasiado rápido.
        $this->postJson('/api/registro', $this->signupData(['sitio_web' => 'http://spam'], $form->json('data.stamp')))->assertStatus(422);
        $this->postJson('/api/registro', $this->signupData([], '123.abc'))->assertStatus(422)->assertJsonValidationErrors('form');
        $this->postJson('/api/registro', $this->signupData([], $form->json('data.stamp')))->assertStatus(422)->assertJsonValidationErrors('form'); // menos de 4 s

        $this->travel(10)->seconds();
        $stamp = $form->json('data.stamp');
        $this->postJson('/api/registro', $this->signupData(['ruc' => '20100100100'], $stamp))->assertStatus(422)->assertJsonValidationErrors('ruc'); // dígito verificador (el RUC del demo de Mifact no lo cumple)
        $this->postJson('/api/registro', $this->signupData(['password' => '123456789012'], $stamp))->assertStatus(422)->assertJsonValidationErrors('password');
        $this->postJson('/api/registro', $this->signupData(['accepted' => ['terminos' => '1.0', 'privacidad' => '1.0']], $stamp))->assertStatus(422)->assertJsonValidationErrors('accepted');
        $this->postJson('/api/registro', $this->signupData(['accepted' => ['terminos' => '0.9', 'privacidad' => '1.0', 'tratamiento' => '1.0']], $stamp))->assertStatus(422);
        $this->assertSame(0, Signup::count());

        $this->postJson('/api/registro', $this->signupData([], $stamp))->assertCreated();
        $this->assertSame(1, Signup::count());
        $this->assertNull(Organization::where('ruc', '20100100101')->first(), 'la organización se crea recién al confirmar');
        $token = $this->tokenFromMail();

        $this->postJson('/api/registro/confirmar', ['token' => $token])->assertOk();
        $org = Organization::where('ruc', '20100100101')->firstOrFail();
        $this->assertSame(['saas', 'prueba', 'prueba'], [$org->kind, $org->plan_key, $org->billing_state]);
        $this->assertSame(now()->addDays(14)->toDateString(), $org->trial_ends_on->toDateString());
        $user = User::where('email', 'gchavez@andina.test')->firstOrFail();
        $this->assertTrue($this->asSystem(fn () => $user->memberships()->withoutGlobalScopes()->first()->role()->withoutGlobalScopes()->value('key') === 'admin'));
        $this->assertSame(3, $this->asSystem(fn () => OrgConsent::withoutGlobalScopes()->where('org_id', $org->id)->count()));
        $this->assertNull(Signup::first()->password_hash, 'la contraseña no queda guardada en el registro');
        $this->postJson('/api/registro/confirmar', ['token' => $token])->assertStatus(422); // un solo uso

        // El mismo RUC no se registra dos veces; un correo con cuenta recibe el mismo mensaje (no se revela).
        $this->postJson('/api/registro', $this->signupData(['email' => 'otra@andina.test'], $stamp))->assertStatus(422)->assertJsonValidationErrors('ruc');
        $this->postJson('/api/registro', $this->signupData(['ruc' => '20601847834'], $stamp))->assertCreated();
        $this->assertSame(1, Signup::count());
    }

    public function test_trial_warnings_then_read_only_then_paying_restores_everything(): void
    {
        [$org, $admin] = $this->trialOrg();
        $this->actingInOrg($admin, $org)->postJson('/api/proyectos', $this->project('ANDI'))->assertCreated();

        $this->travelTo(now()->addDays(11));
        $this->artisan('tfa:billing-daily')->assertSuccessful();
        $this->assertSame(1, $this->notices($org, 'billing'));
        $this->artisan('tfa:billing-daily')->assertSuccessful();
        $this->assertSame(1, $this->notices($org, 'billing'), 'el aviso no se repite');

        $this->travelTo(now()->addDays(4));
        $this->artisan('tfa:billing-daily')->assertSuccessful();
        $org->refresh();
        $this->assertSame('vencida', $org->billing_state);
        $this->assertSame(now()->addDays(90)->toDateString(), $org->delete_after->toDateString());

        // Solo lectura: se ve todo, no se cambia nada… salvo pagar.
        $this->actingInOrg($admin, $org)->getJson('/api/proyectos')->assertOk();
        $this->postJson('/api/proyectos', $this->project('NUEV'))->assertStatus(423)->assertJsonPath('code', 'read_only');
        $this->putJson('/api/proyectos/ANDI', ['name' => 'Otro'])->assertStatus(423);
        $this->getJson('/api/plan')->assertOk()->assertJsonPath('data.read_only', true);
        $this->getJson('/api/auth/yo')->assertOk();

        $this->fakeGateways();
        $id = $this->postJson('/api/plan/pagar', ['plan' => 'profesional', 'cycle' => 'mensual', 'mode' => 'periodo', 'invoice_type' => 'factura'])->assertCreated()->json('data.id');
        $this->notify('payment', 'MP-900', ['MP-900' => $this->mpPayment('MP-900', "tfa-pay-{$id}", 299)]);
        $org->refresh();
        $this->assertSame(['activa', 'profesional', null], [$org->billing_state, $org->plan_key, $org->delete_after]);
        $this->postJson('/api/proyectos', $this->project('NUEV'))->assertCreated();
    }

    // ───────────────────────── Límites y módulos ─────────────────────────

    public function test_plan_limits_block_only_new_things_and_modules_follow_the_plan(): void
    {
        [$org, $admin] = $this->trialOrg();
        $org->forceFill(['plan_key' => 'basico', 'billing_state' => 'activa', 'paid_until' => now()->addMonth()->toDateString()])->save();

        $this->actingInOrg($admin, $org)->postJson('/api/proyectos', $this->project('UNO'))->assertCreated();
        $this->postJson('/api/proyectos', $this->project('DOS'))->assertStatus(402)->assertJsonPath('code', 'plan_limit');
        $this->getJson('/api/proyectos/UNO')->assertOk(); // lo existente sigue

        // Básico: 3 usuarios. El administrador + 2 invitaciones pendientes = 3.
        $role = $this->asSystem(fn () => Role::where('org_id', $org->id)->where('key', 'usuario')->value('id'));
        $this->postJson('/api/org/usuarios/invitar', ['email' => 'a@andina.test', 'role_id' => $role])->assertSuccessful();
        $this->postJson('/api/org/usuarios/invitar', ['email' => 'b@andina.test', 'role_id' => $role])->assertSuccessful();
        $this->postJson('/api/org/usuarios/invitar', ['email' => 'c@andina.test', 'role_id' => $role])->assertStatus(402);

        // Básico no trae auditorías ni cobertura ampliada.
        $this->postJson('/api/proyectos/UNO/seguridad/activos', ['kind' => 'api', 'ref' => 'https://api.andina.test', 'criticality' => 'alta'])->assertStatus(402)->assertJsonPath('code', 'plan_feature');
        $this->postJson('/api/proyectos/UNO/seguridad/activos', ['kind' => 'repo', 'ref' => 'https://github.com/andina/portal', 'criticality' => 'alta'])->assertCreated();
        $this->postJson('/api/auditorias', ['project_id' => 1])->assertStatus(402);
        $this->getJson('/api/auditorias')->assertOk(); // tras bajar de plan se siguen viendo
        $this->getJson('/api/portal')->assertStatus(402);
        $this->getJson('/api/auth/yo')->assertOk();
        $this->getJson('/api/apariencia')->assertOk()->assertJsonPath('data.plan.features.audits', false)->assertJsonPath('data.plan.name', 'Básico');

        $usage = collect($this->getJson('/api/plan')->assertOk()->json('data.usage'))->keyBy('key');
        $this->assertSame([1, 1], [$usage['projects']['used'], $usage['projects']['limit']]);
        $this->assertSame(100, $usage['projects']['percent']);

        // El aviso del 80 % llega una vez al mes.
        $this->artisan('tfa:billing-daily')->assertSuccessful();
        $first = $this->notices($org, 'billing');
        $this->assertGreaterThan(0, $first);
        $this->artisan('tfa:billing-daily')->assertSuccessful();
        $this->assertSame($first, $this->notices($org, 'billing'));
    }

    // ───────────────────────── Mercado Pago y comprobantes ─────────────────────────

    public function test_one_time_payment_applies_once_and_issues_the_invoice_with_its_files(): void
    {
        [$org, $admin] = $this->trialOrg();
        $this->fakeGateways();

        $this->actingInOrg($admin, $org)->postJson('/api/plan/pagar', ['plan' => 'prueba', 'cycle' => 'mensual', 'mode' => 'periodo', 'invoice_type' => 'boleta'])->assertStatus(422); // no se vende
        $res = $this->postJson('/api/plan/pagar', ['plan' => 'profesional', 'cycle' => 'mensual', 'mode' => 'periodo', 'invoice_type' => 'factura'])->assertCreated();
        $this->assertStringContainsString('mercadopago', (string) $res->json('data.checkout_url'));
        $this->postJson('/api/plan/pagar', ['plan' => 'empresa', 'cycle' => 'mensual', 'mode' => 'periodo', 'invoice_type' => 'factura'])->assertStatus(422); // ya hay uno pendiente
        $id = $res->json('data.id');
        Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/checkout/preferences') && $r['external_reference'] === "tfa-pay-{$id}" && (float) $r['items'][0]['unit_price'] === 299.0);

        // Aviso sin firma, con firma de otra clave o con un monto menor: no se aplica nada.
        $this->postJson('/api/pagos/mercadopago/aviso?data.id=MP-1&type=payment', ['type' => 'payment', 'data' => ['id' => 'MP-1']])->assertForbidden();
        $this->notify('payment', 'MP-1', ['MP-1' => $this->mpPayment('MP-1', "tfa-pay-{$id}", 299)], 'otra-clave')->assertForbidden();
        $this->notify('payment', 'MP-2', ['MP-2' => $this->mpPayment('MP-2', "tfa-pay-{$id}", 1)])->assertOk();
        $this->assertSame('prueba', $org->refresh()->billing_state);

        $this->notify('payment', 'MP-1', ['MP-1' => $this->mpPayment('MP-1', "tfa-pay-{$id}", 299, 'yape')])->assertOk();
        $this->notify('payment', 'MP-1', ['MP-1' => $this->mpPayment('MP-1', "tfa-pay-{$id}", 299, 'yape')])->assertOk(); // repetido
        $org->refresh();
        $this->assertSame(['activa', 'profesional'], [$org->billing_state, $org->plan_key]);
        $this->assertSame(now()->addMonth()->subDay()->toDateString(), $org->paid_until->toDateString(), 'el periodo se suma una sola vez');

        $invoices = $this->asSystem(fn () => BillingInvoice::where('org_id', $org->id)->get());
        $this->assertCount(1, $invoices);
        $invoice = $invoices->first();
        $this->assertSame(['factura', 'F001', 1, 'aceptado', '6', '20100100100'], [$invoice->type, $invoice->series, $invoice->number, $invoice->status, $invoice->customer_doc_type, $invoice->customer_doc]);
        $this->assertSame(['253.39', '45.61', '299.00'], [$invoice->subtotal, $invoice->igv, $invoice->total]);
        Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), 'SendInvoice') && $r['COD_TIP_CPE'] === '01' && $r['MNT_TOT'] === '299.00' && $r['NUM_CORRE_CPE'] === '00000001');
        $this->assertNotNull($invoice->emailed_at);

        $payments = $this->getJson('/api/plan')->assertOk()->json('data.payments');
        $this->assertSame('Yape', $payments[0]['method']);
        $this->get("/api/plan/comprobantes/{$invoice->id}/pdf")->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->get("/api/plan/comprobantes/{$invoice->id}/cdr")->assertOk();

        // Otra organización no ve ni descarga nada de esta.
        $other = $this->makeOrg('otra', 'Otra');
        $outsider = $this->withMfa($this->makeMember($other, 'admin'));
        $this->actingInOrg($outsider, $other)->get("/api/plan/comprobantes/{$invoice->id}/pdf")->assertNotFound();
        $this->getJson('/api/plan')->assertOk()->assertJsonCount(0, 'data.payments');
        $this->postJson("/api/plan/pagos/{$id}/cancelar")->assertNotFound();
        // Un usuario común de la misma organización no entra a Plan y pagos.
        $common = $this->makeMember($org, 'usuario');
        $this->actingInOrg($common, $org)->getJson('/api/plan')->assertForbidden();
    }

    public function test_mifact_down_leaves_invoice_pending_and_it_is_retried(): void
    {
        [$org, $admin] = $this->trialOrg();
        $org->forceFill(['ruc' => null])->save();
        $calls = 0;
        $payId = null;
        Http::fake([
            self::MP.'/checkout/preferences' => Http::response(['id' => 'PREF-1', 'init_point' => 'https://www.mercadopago.com.pe/checkout/1', 'sandbox_init_point' => 'https://sandbox.mercadopago.com.pe/checkout/1']),
            self::MP.'/v1/payments/MP-7' => function () use (&$payId) {
                return Http::response($this->mpPayment('MP-7', "tfa-pay-{$payId}", 99));
            },
            self::MIFACT.'*' => function () use (&$calls) {
                return ++$calls === 1 ? Http::response('error', 500) : Http::response($this->mifactOk());
            },
        ]);
        $payId = $this->actingInOrg($admin, $org)->postJson('/api/plan/pagar', ['plan' => 'basico', 'cycle' => 'mensual', 'mode' => 'periodo', 'invoice_type' => 'boleta'])->assertCreated()->json('data.id');
        $this->notify('payment', 'MP-7', [])->assertOk();
        $invoice = $this->asSystem(fn () => BillingInvoice::where('org_id', $org->id)->firstOrFail());
        $this->assertSame(['boleta', 'B001', 'pendiente', '0'], [$invoice->type, $invoice->series, $invoice->status, $invoice->customer_doc_type]);
        $this->assertNotNull($invoice->next_attempt_at);
        $this->assertSame('activa', $org->refresh()->billing_state, 'el pago vale aunque el comprobante se demore');

        $this->travel(6)->minutes();
        $this->artisan('tfa:billing-invoices')->assertSuccessful();
        $this->assertSame('aceptado', $this->asSystem(fn () => $invoice->refresh()->status));
    }

    public function test_subscription_charges_plan_changes_and_rejections(): void
    {
        [$org, $admin] = $this->trialOrg();
        $this->fakeGateways();
        $this->actingInOrg($admin, $org)->postJson('/api/plan/pagar', ['plan' => 'profesional', 'cycle' => 'mensual', 'mode' => 'suscripcion', 'invoice_type' => 'factura'])->assertCreated()->assertJsonPath('data.checkout_url', 'https://www.mercadopago.com.pe/subscriptions/checkout?preapproval_id=PRE-1');
        Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/preapproval') && $r['external_reference'] === "tfa-org-{$org->id}" && $r['auto_recurring']['frequency'] === 1 && $r['status'] === 'pending');
        $this->assertSame('PRE-1', $org->refresh()->mp_preapproval_id);

        // Primer cobro de la suscripción.
        $this->notify('subscription_preapproval', 'PRE-1', [])->assertOk();
        $this->assertSame('authorized', $org->refresh()->mp_preapproval_status);
        $this->notify('subscription_authorized_payment', 'AP-1', [])->assertOk();
        $org->refresh();
        $this->assertSame(['activa', 'profesional'], [$org->billing_state, $org->plan_key]);
        $this->assertSame(1, $this->asSystem(fn () => BillingPayment::where('org_id', $org->id)->where('status', 'aprobado')->count()));

        // Subir: entra ya; bajar: entra en el próximo cobro.
        $this->postJson('/api/plan/pagar', ['plan' => 'empresa', 'cycle' => 'mensual', 'mode' => 'suscripcion', 'invoice_type' => 'factura'])->assertOk();
        $this->assertSame('empresa', $org->refresh()->plan_key);
        Http::assertSent(fn (HttpRequest $r) => $r->method() === 'PUT' && str_ends_with($r->url(), '/preapproval/PRE-1') && (float) $r['auto_recurring']['transaction_amount'] === 799.0);
        $this->postJson('/api/plan/pagar', ['plan' => 'basico', 'cycle' => 'mensual', 'mode' => 'suscripcion', 'invoice_type' => 'factura'])->assertOk();
        $this->assertSame(['empresa', 'basico'], [$org->refresh()->plan_key, $org->pending_plan_key]);

        // Vence sin cobro: atrasada; Mercado Pago rechaza; a los 15 días, solo lectura.
        $this->travelTo($org->paid_until->copy()->addDays(2));
        $this->artisan('tfa:billing-daily')->assertSuccessful();
        $this->assertSame('atrasada', $org->refresh()->billing_state);
        $this->notify('payment', 'MP-REJ', ['MP-REJ' => $this->mpPayment('MP-REJ', "tfa-org-{$org->id}", 99, 'tarjeta', 'rejected')])->assertOk();
        $this->assertSame('atrasada', $org->refresh()->billing_state);
        $this->travel(14)->days();
        $this->artisan('tfa:billing-daily')->assertSuccessful();
        $this->assertSame('vencida', $org->refresh()->billing_state);

        // El siguiente cobro aprobado aplica el plan pendiente y reactiva la cuenta.
        $this->notify('payment', 'MP-OK', ['MP-OK' => $this->mpPayment('MP-OK', "tfa-org-{$org->id}", 99)])->assertOk();
        $org->refresh();
        $this->assertSame(['activa', 'basico', null], [$org->billing_state, $org->plan_key, $org->pending_plan_key]);
    }

    public function test_transfer_is_confirmed_only_by_the_superadmin_and_refund_issues_credit_note(): void
    {
        [$org, $admin] = $this->trialOrg();
        $this->fakeGateways();
        $this->actingInOrg($admin, $org)->postJson('/api/plan/pagar', ['plan' => 'empresa', 'cycle' => 'anual', 'mode' => 'transferencia', 'invoice_type' => 'factura'])->assertStatus(422)->assertJsonValidationErrors('note');
        $id = $this->postJson('/api/plan/pagar', ['plan' => 'empresa', 'cycle' => 'anual', 'mode' => 'transferencia', 'invoice_type' => 'factura', 'note' => 'Operación 123456 BCP'])->assertCreated()->json('data.id');
        $this->postJson("/api/plataforma/pagos/{$id}/confirmar")->assertForbidden();

        $super = $this->superadmin();
        $this->actingAs($super)->getJson('/api/plataforma/negocio')->assertOk()->assertJsonPath('data.transfers.0.note', 'Operación 123456 BCP')->assertJsonPath('data.metrics.trial', 1);
        $this->postJson("/api/plataforma/pagos/{$id}/confirmar")->assertOk();
        $org->refresh();
        $this->assertSame(['activa', 'empresa', 'anual'], [$org->billing_state, $org->plan_key, $org->billing_cycle]);
        $this->assertSame(now()->addYear()->subDay()->toDateString(), $org->paid_until->toDateString());
        $this->postJson("/api/plataforma/pagos/{$id}/confirmar")->assertNotFound(); // ya no está pendiente

        $this->postJson("/api/plataforma/pagos/{$id}/devolver", ['reason' => 'corto'])->assertStatus(422);
        $this->postJson("/api/plataforma/pagos/{$id}/devolver", ['reason' => 'El cliente pidió la devolución dentro del plazo'])->assertOk();
        $note = $this->asSystem(fn () => BillingInvoice::where('org_id', $org->id)->where('type', 'nota_credito')->firstOrFail());
        $this->assertSame(['FC01', 'aceptado'], [$note->series, $note->status]);
        Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), 'SendInvoice') && $r['COD_TIP_CPE'] === '07' && $r['docs_referenciado'][0]['NUM_SERIE_CPE_REF'] === 'F001');
        $this->assertSame('reembolsado', $this->asSystem(fn () => BillingPayment::find($id)->status));
    }

    public function test_superadmin_edits_plans_signup_and_legal_texts(): void
    {
        $super = $this->superadmin();
        [$org, $admin] = $this->trialOrg();
        $plan = ['name' => 'Básico', 'price_month' => 120, 'price_year' => 1200, 'public' => true, 'limits' => ['users' => 5, 'projects' => 2, 'assets' => 10, 'scan_minutes' => 200, 'storage_gb' => null], 'features' => ['audits' => false, 'portal' => false, 'coverage' => false, 'cloud' => false]];
        $this->actingInOrg($admin, $org)->putJson('/api/plataforma/planes/basico', $plan)->assertForbidden();
        $this->actingAs($super)->putJson('/api/plataforma/planes/basico', $plan)->assertOk();
        $this->assertSame('120.00', Plan::find('basico')->price_month);
        $this->putJson('/api/plataforma/planes/prueba', ['public' => true] + $plan)->assertStatus(422);

        $this->putJson('/api/plataforma/registro', ['enabled' => true])->assertOk();
        $this->assertTrue(Signups::enabled());
        $this->postJson('/api/plataforma/textos-legales', ['kind' => 'terminos', 'version' => '1.0', 'body' => str_repeat('Texto aprobado. ', 10)])->assertStatus(422);
        $this->postJson('/api/plataforma/textos-legales', ['kind' => 'terminos', 'version' => '1.1', 'body' => str_repeat('Texto aprobado. ', 10)])->assertCreated();
        $this->assertSame('1.1', Signups::currentVersions()['terminos']);

        $this->postJson("/api/plataforma/organizaciones/{$org->id}/prueba", ['days' => 7])->assertOk();
        $this->assertSame(now()->addDays(21)->toDateString(), $org->refresh()->trial_ends_on->toDateString());
        $this->getJson('/api/plataforma/organizaciones')->assertOk()->assertJsonFragment(['plan' => 'Prueba gratuita', 'billing_state' => 'prueba']);
    }

    public function test_with_invoicing_off_payments_work_but_no_invoice_is_created_or_numbered(): void
    {
        BillingConfig::save(BillingConfig::MIFACT, ['enabled' => false], null);
        [$org, $admin] = $this->trialOrg();
        $this->fakeGateways();
        $id = $this->actingInOrg($admin, $org)->postJson('/api/plan/pagar', ['plan' => 'profesional', 'cycle' => 'mensual', 'mode' => 'periodo', 'invoice_type' => 'factura'])->assertCreated()->json('data.id');
        $this->notify('payment', 'MP-OFF', ['MP-OFF' => $this->mpPayment('MP-OFF', "tfa-pay-{$id}", 299)])->assertOk();

        $this->assertSame('activa', $org->refresh()->billing_state);
        $this->assertSame(0, $this->asSystem(fn () => BillingInvoice::count()));
        $this->assertSame(0, DB::table('billing_series')->count(), 'no se gasta ningún número');
        Http::assertNotSent(fn (HttpRequest $r) => str_contains($r->url(), 'mifact'));
        $this->getJson('/api/plan')->assertOk()->assertJsonPath('data.invoicing_on', false)->assertJsonPath('data.payments.0.invoice', null);

        // La tarea de reintentos no hace nada y la devolución no emite nota de crédito.
        $this->artisan('tfa:billing-invoices')->expectsOutputToContain('0')->assertSuccessful();
        $this->actingAs($this->superadmin())->getJson('/api/plataforma/negocio')->assertOk()->assertJsonPath('data.invoicing_on', false);
        $this->postJson("/api/plataforma/pagos/{$id}/devolver", ['reason' => 'Devolución pedida por el cliente'])->assertOk();
        $this->assertSame(0, $this->asSystem(fn () => BillingInvoice::count()));
    }

    public function test_superadmin_connects_mercadopago_and_mifact_with_mfa_and_keys_never_come_back(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class); // se prueban muchas combinaciones seguidas
        [$org, $admin] = $this->trialOrg();
        BillingConfig::forget(BillingConfig::MP);
        BillingConfig::forget(BillingConfig::MIFACT);
        Http::fake([
            self::MP.'/users/me' => fn (HttpRequest $r) => $r->header('Authorization')[0] === 'Bearer TEST-buena'
                ? Http::response(['id' => 99, 'nickname' => 'TESTUSER_TASKFLOW', 'site_id' => 'MPE', 'tags' => ['test_user']])
                : Http::response(['message' => 'invalid access token'], 401),
            self::MIFACT.'GetEstatusInvoice' => fn (HttpRequest $r) => Http::response(['errors' => $r['TOKEN'] === 'token-bueno' ? 'El documento consultado no existe: CPE' : 'Error : Bad Data.']),
        ]);

        // Un administrador de organización no entra; el superadministrador necesita su segundo factor.
        $this->actingInOrg($admin, $org)->getJson('/api/plataforma/cobros')->assertForbidden();
        $super = $this->superadmin();
        $this->actingAs($super)->getJson('/api/plataforma/cobros')->assertOk()->assertJsonPath('data.payments_on', false)->assertJsonPath('data.invoicing_on', false);
        $this->putJson('/api/plataforma/cobros/mercadopago', ['enabled' => true, 'access_token' => 'TEST-buena'])->assertStatus(422)->assertJsonValidationErrors('code');
        $this->putJson('/api/plataforma/cobros/mercadopago', ['enabled' => true, 'access_token' => 'TEST-mala', 'code' => $this->totp($super)])->assertStatus(422)->assertJsonValidationErrors('access_token');
        $this->putJson('/api/plataforma/cobros/mercadopago', ['enabled' => true, 'access_token' => 'TEST-buena', 'webhook_secret' => 'secreto-avisos', 'code' => $this->totp($super)])->assertOk();

        $res = $this->getJson('/api/plataforma/cobros')->assertOk()->assertJsonPath('data.payments_on', true)
            ->assertJsonPath('data.mercadopago.account.name', 'TESTUSER_TASKFLOW')->assertJsonPath('data.mercadopago.account.test', true)
            ->assertJsonPath('data.mercadopago.access_token.last4', 'uena');
        $this->assertStringNotContainsString('TEST-buena', $res->getContent());
        $this->assertStringNotContainsString('secreto-avisos', $res->getContent());
        $this->assertStringNotContainsString('TEST-buena', (string) DB::table('platform_settings')->where('key', BillingConfig::MP)->value('value'), 'cifrada en la base');
        // Guardar sin pegar la clave la conserva.
        $this->putJson('/api/plataforma/cobros/mercadopago', ['enabled' => true, 'transfer_instructions' => 'BCP 191-1234567-0-12', 'code' => $this->totp($super)])->assertOk();
        $this->assertSame('TEST-buena', BillingConfig::mercadoPago()['access_token']);
        $this->postJson('/api/plataforma/cobros/mercadopago/probar')->assertOk();
        $this->assertTrue($this->asSystem(fn () => DB::table('audit_logs')->where('action', 'platform.payments_mp')->exists()));
        $this->assertFalse($this->asSystem(fn () => DB::table('audit_logs')->whereRaw('CAST("after" AS text) LIKE ?', ['%TEST-buena%'])->exists()), 'la bitácora no guarda la clave');

        // Mifact: no se activa sin emisor completo ni con un token que Mifact no reconoce.
        $mifact = ['enabled' => true, 'base_url' => self::MIFACT, 'series_factura' => 'F001', 'series_boleta' => 'B001', 'series_nota_factura' => 'FC01', 'series_nota_boleta' => 'BC01', 'first_number' => 1];
        $this->putJson('/api/plataforma/cobros/mifact', $mifact + ['token' => 'token-bueno', 'code' => $this->totp($super)])->assertStatus(422)->assertJsonValidationErrors('issuer_ruc');
        $issuer = ['issuer_ruc' => '20100100101', 'issuer_name' => 'Sello de Software SAC', 'issuer_address' => 'Lima', 'issuer_ubigeo' => '150101'];
        $this->putJson('/api/plataforma/cobros/mifact', $mifact + $issuer + ['token' => 'token-malo', 'code' => $this->totp($super)])->assertStatus(422)->assertJsonValidationErrors('token');
        $this->putJson('/api/plataforma/cobros/mifact', ['series_boleta' => 'F002'] + $mifact + $issuer + ['token' => 'token-bueno', 'code' => $this->totp($super)])->assertStatus(422)->assertJsonValidationErrors('series_boleta');
        $this->assertFalse(BillingConfig::invoicingOn());
        $this->putJson('/api/plataforma/cobros/mifact', $mifact + $issuer + ['token' => 'token-bueno', 'code' => $this->totp($super)])->assertOk();
        $this->assertTrue(BillingConfig::invoicingOn());
        $this->postJson('/api/plataforma/cobros/mifact/probar')->assertOk();
        $this->assertStringNotContainsString('token-bueno', $this->getJson('/api/plataforma/cobros')->getContent());

        // Desconectar Mercado Pago deja solo la transferencia.
        $this->deleteJson('/api/plataforma/cobros/mercadopago', ['code' => $this->totp($super)])->assertOk();
        $this->assertFalse(BillingConfig::paymentsOn());
        $this->actingInOrg($admin, $org)->getJson('/api/plan')->assertOk()->assertJsonPath('data.gateway.configured', false);
        $this->postJson('/api/plan/pagar', ['plan' => 'basico', 'cycle' => 'mensual', 'mode' => 'periodo', 'invoice_type' => 'boleta'])->assertStatus(422);
    }

    // ───────────────────────── Cerrar, exportar y borrar ─────────────────────────

    public function test_close_export_reopen_and_purge_keeps_public_report_verification(): void
    {
        [$org, $admin] = $this->trialOrg();
        $this->actingInOrg($admin, $org)->postJson('/api/proyectos', $this->project('ANDI'))->assertCreated();
        $type = $this->asSystem(fn () => DB::table('issue_types')->where('org_id', $org->id)->where('key', 'tarea')->value('id'));
        $this->postJson('/api/proyectos/ANDI/incidencias', ['type_id' => $type, 'title' => '=HYPERLINK("http://malo")', 'priority' => 'media'])->assertCreated();
        $token = $this->issuedReport($org, $admin);

        $this->postJson('/api/plan/exportar', ['code' => '000000'])->assertStatus(422);
        $zip = $this->postJson('/api/plan/exportar', ['code' => $this->totp($admin)])->assertOk();
        $file = $zip->baseResponse->getFile()->getPathname();
        $archive = new \ZipArchive;
        $this->assertTrue($archive->open($file) === true);
        $this->assertNotFalse($archive->locateName('datos/projects.json'));
        $csv = (string) $archive->getFromName('csv/incidencias.csv');
        $this->assertStringContainsString("'=HYPERLINK", $csv, 'una fórmula no se ejecuta al abrir en Excel');
        for ($i = 0; $i < $archive->numFiles; $i++) {
            $content = (string) $archive->getFromIndex($i);
            $name = $archive->getNameIndex($i);
            $this->assertDoesNotMatchRegularExpression('/"[a-z_]*(password|secret|token)[a-z_]*"\s*:/i', $content, "{$name} no debe traer claves");
            $this->assertStringNotContainsString($admin->password, $content, "{$name} no debe traer la contraseña");
        }
        $archive->close();

        $this->travel(1)->minutes();
        $this->postJson('/api/plan/cerrar', ['reason' => 'Ya no lo usamos', 'code' => $this->totp($admin)])->assertOk();
        $org->refresh();
        $this->assertSame('cerrada', $org->billing_state);
        $this->postJson('/api/proyectos', $this->project('NUEV'))->assertStatus(423);
        $this->postJson('/api/plan/reactivar')->assertOk();
        $this->assertSame('prueba', $org->refresh()->billing_state);
        $this->travel(1)->minutes();
        $this->postJson('/api/plan/cerrar', ['reason' => 'Ahora sí cerramos', 'code' => $this->totp($admin)])->assertOk();

        // A los 30 días se borra todo, salvo lo que muestra la verificación pública del informe.
        $this->travel(31)->days();
        $this->artisan('tfa:billing-daily')->assertSuccessful();
        $this->assertNull(Organization::withTrashed()->find($org->id));
        $this->assertSame(0, DB::table('projects')->where('org_id', $org->id)->count());
        $this->assertSame(0, DB::table('audit_logs')->where('org_id', $org->id)->count());
        $this->assertNull(User::where('email', $admin->email)->first(), 'la cuenta que solo era de esa organización se borra o se anonimiza');
        $this->getJson("/api/verificar/{$token}")->assertOk()->assertJsonPath('data.state', 'organizacion_cerrada')->assertJsonPath('data.code', 'AUD-2026-001');
    }

    // ───────────────────────── Ayudantes ─────────────────────────

    /** @return array{0: Organization, 1: User} */
    private function trialOrg(): array
    {
        $org = app(ProvisionOrganization::class)->handle(['slug' => 'andina', 'name' => 'Andina SAC', 'kind' => 'saas']);
        $org->forceFill(['ruc' => '20100100100', 'billing_name' => 'Andina SAC', 'billing_email' => 'pagos@andina.test'])->save();

        // Los administradores deben tener el segundo factor (S1) para usar la cuenta.
        return [$org, $this->withMfa($this->makeMember($org, 'admin'))];
    }

    private function superadmin(): User
    {
        return $this->withMfa(User::factory()->create(['is_platform_admin' => true]));
    }

    private function signupData(array $over = [], ?string $stamp = null): array
    {
        return array_merge([
            'business_name' => 'Andina SAC', 'ruc' => '20100100101', 'name' => 'Gabriela Chávez', 'email' => 'gchavez@andina.test',
            'password' => 'Montaña-azul-del-sur-27', 'accepted' => ['terminos' => '1.0', 'privacidad' => '1.0', 'tratamiento' => '1.0'],
            'stamp' => $stamp ?? '', 'sitio_web' => '',
        ], $over);
    }

    private function tokenFromMail(): string
    {
        $token = null;
        Mail::assertSent(NoticeMail::class, function ($mail) use (&$token) {
            if (preg_match('/token=([A-Za-z0-9]{48})/', (string) $mail->actionUrl, $m)) {
                $token = $m[1];
            }

            return $token !== null;
        });

        return $token;
    }

    private function project(string $key): array
    {
        return ['name' => "Proyecto {$key}", 'key' => $key, 'template' => 'scrum', 'lifecycle' => 'agil', 'visibility' => 'privado'];
    }

    private function notices(Organization $org, string $kind): int
    {
        return $this->asSystem(fn () => DB::table('notices')->where('org_id', $org->id)->where('kind', $kind)->count());
    }

    private function fakeGateways(): void
    {
        Http::fake([
            self::MP.'/checkout/preferences' => Http::response(['id' => 'PREF-1', 'init_point' => 'https://www.mercadopago.com.pe/checkout/1', 'sandbox_init_point' => 'https://sandbox.mercadopago.com.pe/checkout/1']),
            self::MP.'/preapproval' => Http::response(['id' => 'PRE-1', 'status' => 'pending', 'init_point' => 'https://www.mercadopago.com.pe/subscriptions/checkout?preapproval_id=PRE-1']),
            self::MP.'/preapproval/PRE-1' => Http::response(['id' => 'PRE-1', 'status' => 'authorized']),
            self::MP.'/authorized_payments/AP-1' => Http::response(['id' => 'AP-1', 'preapproval_id' => 'PRE-1', 'payment' => ['id' => 'MP-SUB-1', 'status' => 'approved']]),
            self::MP.'/v1/payments/MP-SUB-1' => fn () => Http::response($this->mpPayment('MP-SUB-1', 'tfa-org-'.Organization::where('slug', 'andina')->value('id'), 299)),
            self::MP.'/v1/payments/*/refunds' => Http::response(['id' => 'REF-1']),
            self::MP.'/v1/payments/*' => fn (HttpRequest $r) => Http::response($this->payments[basename(parse_url($r->url(), PHP_URL_PATH))] ?? [], isset($this->payments[basename(parse_url($r->url(), PHP_URL_PATH))]) ? 200 : 404),
            self::MIFACT.'*' => Http::response($this->mifactOk()),
        ]);
    }

    /** @var array<string, array<string, mixed>> pagos que «devuelve» Mercado Pago en la prueba en curso */
    private array $payments = [];

    private function notify(string $type, string $id, array $payments, string $secret = self::SECRET)
    {
        $this->payments = $payments + $this->payments;
        $ts = (string) time();
        $requestId = 'req-'.$id;
        $sig = hash_hmac('sha256', 'id:'.strtolower($id).";request-id:{$requestId};ts:{$ts};", $secret);

        return $this->postJson("/api/pagos/mercadopago/aviso?data.id={$id}&type={$type}", ['type' => $type, 'data' => ['id' => $id]], ['x-signature' => "ts={$ts},v1={$sig}", 'x-request-id' => $requestId]);
    }

    private function mpPayment(string $id, string $reference, float $amount, string $method = 'tarjeta', string $status = 'approved'): array
    {
        return [
            'id' => $id, 'status' => $status, 'transaction_amount' => $amount, 'currency_id' => 'PEN', 'external_reference' => $reference,
            'payment_method_id' => $method === 'yape' ? 'yape' : 'visa', 'payment_type_id' => $method === 'yape' ? 'bank_transfer' : 'credit_card',
            'date_approved' => now()->toIso8601String(),
        ];
    }

    private function mifactOk(): array
    {
        return [
            'estado_documento' => '102', 'errors' => '', 'sunat_description' => 'La Factura ha sido aceptada',
            'pdf_bytes' => base64_encode("%PDF-1.4\nComprobante\n%%EOF"), 'xml_enviado' => base64_encode('PK-xml'), 'cdr_sunat' => base64_encode('PK-cdr'),
        ];
    }

    /** @var list<string> códigos de recuperación (cada uno sirve una vez; el código de la app sigue el reloj real) */
    private array $recovery = [];

    private function withMfa(User $user): User
    {
        $mfa = app(MfaService::class);
        $this->recovery = $mfa->enable($user, Totp::code($mfa->start($user), intdiv(time(), 30))) ?? [];

        return $user->fresh();
    }

    private function totp(User $user): string
    {
        return array_shift($this->recovery);
    }

    /** Informe emitido (directo en la base: el flujo completo de auditoría ya se prueba en AuditTest). */
    private function issuedReport(Organization $org, User $admin): string
    {
        $token = str_repeat('a', 24).str_repeat('B', 24);
        app(OrgContext::class)->runForOrg($org->id, function () use ($org, $admin, $token): void {
            $project = DB::table('projects')->where('org_id', $org->id)->value('id');
            $audit = DB::table('audits')->insertGetId(['org_id' => $org->id, 'project_id' => $project, 'code' => 'AUD-2026-001', 'title' => 'Auditoría', 'client_name' => 'Cliente', 'auditor_id' => $admin->id, 'reviewer_id' => $admin->id, 'status' => 'emitida', 'created_at' => now(), 'updated_at' => now()]);
            DB::table('audit_reports')->insert(['org_id' => $org->id, 'audit_id' => $audit, 'version' => 1, 'token' => $token, 'sha256' => str_repeat('c', 64), 'path' => 'informes/x.pdf', 'snapshot' => json_encode(['code' => 'AUD-2026-001', 'issuer' => 'Andina SAC', 'client' => 'Cliente', 'title' => 'Auditoría']), 'score_label' => '90 %', 'score' => 90, 'verdict' => 'aprobado', 'issued_by_name' => 'Admin', 'issued_at' => now(), 'valid_until' => now()->addYear()->toDateString(), 'status' => 'vigente', 'created_at' => now(), 'updated_at' => now()]);
        });

        return $token;
    }
}

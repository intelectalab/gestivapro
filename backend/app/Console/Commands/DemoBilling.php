<?php

namespace App\Console\Commands;

use App\Models\BillingPayment;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\OrgConsent;
use App\Models\Role;
use App\Models\User;
use App\Support\Organizations\ProvisionOrganization;
use App\Support\Tenancy\OrgContext;
use Illuminate\Support\Str;

/**
 * S14 · Demostración de la venta del SaaS (solo local, precios de prueba D-05):
 *  - Comercial Andina paga el plan Profesional con cobro automático (dos pagos);
 *  - cuatro organizaciones más, una por situación, para «Negocio y planes»: pago atrasado, prueba por
 *    vencer (con una transferencia por confirmar), al 100 % de usuarios y una en solo lectura.
 * Sin comprobantes: la facturación electrónica viene apagada (se activa al final, con el token de Mifact).
 */
class DemoBilling
{
    public function __construct(private readonly OrgContext $context, private readonly ProvisionOrganization $provision) {}

    public function create(): void
    {
        $this->context->runAsSystem(function (): void {
            $andina = Organization::where('slug', 'comercial-andina')->first();
            if (! $andina || BillingPayment::where('org_id', $andina->id)->exists()) {
                return;
            }
            $andina->forceFill([
                'ruc' => '20601847834', 'billing_name' => 'COMERCIAL ANDINA S.A.C.', 'billing_address' => 'Av. Javier Prado Este 1234, San Isidro, Lima',
                'billing_email' => 'pagos@andina.test', 'plan_key' => 'profesional', 'billing_state' => 'activa', 'billing_cycle' => 'mensual',
                'trial_ends_on' => now()->subDays(50)->toDateString(), 'paid_until' => now()->addMonth()->subDay()->toDateString(),
                'mp_preapproval_id' => 'DEMO-PRE-ANDINA', 'mp_preapproval_status' => 'authorized',
            ])->save();
            $admin = User::where('email', 'admin@andina.test')->first();
            foreach (['terminos', 'privacidad', 'tratamiento'] as $kind) {
                OrgConsent::forceCreate(['org_id' => $andina->id, 'user_id' => $admin?->id, 'kind' => $kind, 'version' => '1.0', 'ip' => '127.0.0.1', 'accepted_at' => now()->subDays(64)]);
            }
            $this->paid($andina, 'suscripcion', 'profesional', 'Profesional', '299.00', now()->subMonth(), 'tarjeta', 1);
            $this->paid($andina, 'suscripcion', 'profesional', 'Profesional', '299.00', now()->startOfDay()->addHours(9)->min(now()), 'yape', 2);

            $situations = [
                ['moda-lima', 'Moda Lima SAC', '20512345678', ['plan_key' => 'profesional', 'billing_state' => 'atrasada', 'paid_until' => now()->subDays(11)->toDateString(), 'past_due_since' => now()->subDays(10)->toDateString(), 'trial_ends_on' => now()->subMonths(4)->toDateString()]],
                ['hoteles-del-sur', 'Hoteles del Sur SAC', '20498765432', ['plan_key' => 'prueba', 'billing_state' => 'prueba', 'trial_ends_on' => now()->addDays(2)->toDateString()]],
                ['grupo-norte', 'Grupo Norte EIRL', '20123456789', ['plan_key' => 'basico', 'billing_state' => 'activa', 'paid_until' => now()->addDays(12)->toDateString(), 'trial_ends_on' => now()->subMonths(2)->toDateString()]],
                ['taller-sur', 'Taller Sur EIRL', '20345678901', ['plan_key' => 'prueba', 'billing_state' => 'vencida', 'trial_ends_on' => now()->subDays(20)->toDateString(), 'delete_after' => now()->addDays(70)->toDateString()]],
            ];
            foreach ($situations as [$slug, $name, $ruc, $state]) {
                if (Organization::where('slug', $slug)->exists()) {
                    continue;
                }
                $org = $this->provision->handle(['slug' => $slug, 'name' => $name, 'kind' => 'saas']);
                $org->forceFill(['ruc' => $ruc, 'billing_name' => Str::upper($name), 'billing_email' => "pagos@{$slug}.test"] + $state)->save();
                $this->people($org, $slug === 'grupo-norte' ? 3 : 1);
            }
            $moda = Organization::where('slug', 'moda-lima')->first();
            $this->paid($moda, 'suscripcion', 'profesional', 'Profesional', '299.00', now()->subDays(42), 'tarjeta', 3);
            $this->context->runForOrg($moda->id, fn () => BillingPayment::create(['kind' => 'suscripcion', 'plan_key' => 'profesional', 'plan_name' => 'Profesional', 'cycle' => 'mensual', 'amount' => '299.00', 'status' => 'rechazado', 'method' => 'tarjeta', 'gateway_payment_id' => 'DEMO-REJ-1', 'invoice_type' => 'factura']));
            $grupo = Organization::where('slug', 'grupo-norte')->first();
            $this->paid($grupo, 'periodo', 'basico', 'Básico', '99.00', now()->subDays(18), 'yape', 4);
            $hoteles = Organization::where('slug', 'hoteles-del-sur')->first();
            $this->context->runForOrg($hoteles->id, fn () => BillingPayment::create(['kind' => 'transferencia', 'plan_key' => 'profesional', 'plan_name' => 'Profesional', 'cycle' => 'anual', 'amount' => '2990.00', 'status' => 'pendiente', 'note' => 'Transferencia BCP, operación 0045871', 'invoice_type' => 'factura']));
        });
    }

    /** Pago aprobado. Sin comprobante: la facturación electrónica viene apagada hasta el final del proyecto. */
    private function paid(Organization $org, string $kind, string $planKey, string $planName, string $amount, $paidAt, string $method, int $number): void
    {
        $this->context->runForOrg($org->id, function () use ($org, $kind, $planKey, $planName, $amount, $paidAt, $method, $number): void {
            $payment = BillingPayment::create([
                'kind' => $kind, 'plan_key' => $planKey, 'plan_name' => $planName, 'cycle' => 'mensual', 'amount' => $amount, 'status' => 'aprobado',
                'method' => $method, 'gateway_payment_id' => "DEMO-{$org->slug}-{$number}", 'invoice_type' => 'factura',
                'period_start' => $paidAt->toDateString(), 'period_end' => $paidAt->copy()->addMonth()->subDay()->toDateString(), 'paid_at' => $paidAt,
            ]);
            $payment->forceFill(['created_at' => $paidAt, 'updated_at' => $paidAt])->save();
        });
    }

    /** Personas de la organización (no ingresan en la demostración: clave al azar y sin aviso). */
    private function people(Organization $org, int $count): void
    {
        $admin = Role::where('org_id', $org->id)->where('key', 'admin')->value('id');
        $user = Role::where('org_id', $org->id)->where('key', 'usuario')->value('id');
        for ($n = 1; $n <= $count; $n++) {
            $person = User::firstOrNew(['email' => "persona{$n}@{$org->slug}.test"]);
            $person->forceFill(['name' => $n === 1 ? "Administración {$org->name}" : "Persona {$n} de {$org->name}", 'password' => Str::random(40), 'password_changed_at' => now(), 'status' => 'activo'])->save();
            Membership::forceCreate(['org_id' => $org->id, 'user_id' => $person->id, 'role_id' => $n === 1 ? $admin : $user, 'status' => 'activa']);
        }
    }
}

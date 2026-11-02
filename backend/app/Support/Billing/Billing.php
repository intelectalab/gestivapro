<?php

namespace App\Support\Billing;

use App\Mail\NoticeMail;
use App\Models\BillingInvoice;
use App\Models\BillingPayment;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\Plan;
use App\Models\User;
use App\Support\Audit\AuditLogger;
use App\Support\Notify\Notifier;
use App\Support\Tenancy\OrgContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

/**
 * Cobro del plan de cada organización SaaS (S14-2, S14-3, S14-4, S14-6).
 *
 * Estados: prueba (14 días) → activa (pagada hasta una fecha) → atrasada (venció sin pago; Mercado Pago
 * reintenta) → vencida (15 días después, o al terminar la prueba sin pago: solo lectura) · cerrada (la
 * cerró su administrador: solo lectura 30 días y se borra). Un pago aprobado siempre deja la cuenta activa.
 *
 * Un pago se confirma solo con lo que dice Mercado Pago al leerlo con nuestra clave (aviso firmado o
 * «Ya pagué, revisar»), o con la confirmación del superadministrador si fue por transferencia.
 */
class Billing
{
    public function __construct(
        private readonly OrgContext $context,
        private readonly MercadoPago $mp,
        private readonly Invoices $invoices,
        private readonly Notifier $notifier,
        private readonly AuditLogger $audit,
    ) {}

    /** S14-2: prueba de 14 días con los límites de Profesional, sin tarjeta. */
    public function startTrial(Organization $org): void
    {
        $org->forceFill([
            'plan_key' => 'prueba', 'billing_state' => 'prueba', 'billing_cycle' => 'mensual',
            'trial_ends_on' => now()->addDays((int) config('billing.trial_days'))->toDateString(),
        ])->save();
    }

    /**
     * Pide pagar un plan: cobro automático (suscripción), pago del periodo (Checkout Pro) o transferencia.
     * Devuelve el pago pendiente; en línea trae la página de Mercado Pago a la que hay que ir.
     */
    public function request(Organization $org, Plan $plan, string $cycle, string $mode, string $invoiceType, User $by, ?string $note = null): BillingPayment
    {
        $amount = $plan->price($cycle);
        if (! $plan->public || $amount === null || (float) $amount <= 0) {
            throw ValidationException::withMessages(['plan' => 'Ese plan no se puede contratar en línea.']);
        }
        if ($invoiceType === 'factura' && strlen((string) $org->ruc) !== 11) {
            throw ValidationException::withMessages(['invoice_type' => 'Para factura, primero guarda el RUC de la organización.']);
        }
        if ($org->billing_state === 'cerrada') {
            throw ValidationException::withMessages(['plan' => 'La cuenta está cerrada: primero reactívala.']);
        }

        $this->expireOld($org);

        return DB::transaction(function () use ($org, $plan, $cycle, $mode, $invoiceType, $by, $note, $amount): BillingPayment {
            $locked = Organization::whereKey($org->id)->lockForUpdate()->first();
            $payment = $this->context->runForOrg($org->id, function () use ($plan, $cycle, $mode, $invoiceType, $by, $note, $amount): BillingPayment {
                // Una suscripción pedida y no autorizada se reemplaza por la nueva.
                if ($mode === 'suscripcion') {
                    BillingPayment::where('status', 'pendiente')->where('kind', 'suscripcion')->update(['status' => 'vencido']);
                }
                if (BillingPayment::where('status', 'pendiente')->where('kind', '!=', 'suscripcion')->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))->exists()) {
                    throw ValidationException::withMessages(['plan' => 'Ya hay un pago pendiente. Págalo o cancélalo antes de pedir otro.']);
                }

                return BillingPayment::create([
                    'kind' => $mode, 'plan_key' => $plan->key, 'plan_name' => $plan->name, 'cycle' => $cycle, 'amount' => $amount,
                    'currency' => config('billing.currency'), 'status' => 'pendiente', 'invoice_type' => $invoiceType,
                    'note' => $note ? mb_substr($note, 0, 500) : null, 'requested_by' => $by->id,
                    'expires_at' => $mode === 'periodo' ? now()->addDays((int) config('billing.order_expiration_days')) : null,
                ]);
            });

            $back = rtrim((string) config('app.frontend_url'), '/').'/plan-y-pagos?volver=1';
            $title = "Sello de Software · Plan {$plan->name} ({$cycle})";
            if ($mode === 'suscripcion') {
                $sub = $this->mp->createSubscription("tfa-org-{$locked->id}", $title, $locked->billing_email ?: $by->email, $amount, $cycle, $back);
                $locked->forceFill(['mp_preapproval_id' => $sub['id'], 'mp_preapproval_status' => $sub['status'] ?: 'pending'])->save();
                $payment->forceFill(['gateway_ref' => $sub['id'], 'checkout_url' => $sub['url']])->save();
            } elseif ($mode === 'periodo') {
                $checkout = $this->mp->createCheckout("tfa-pay-{$payment->id}", $title, $amount, ['return' => $back, 'webhook' => rtrim((string) config('app.url'), '/').'/api/pagos/mercadopago/aviso'], $payment->expires_at);
                $payment->forceFill(['gateway_ref' => $checkout['id'], 'checkout_url' => $checkout['url']])->save();
            }
            $this->audit->record('billing.request', "Pidió pagar el plan {$plan->name} ({$cycle}) · ".BillingPayment::KINDS[$mode], $payment);
            if ($mode === 'transferencia') {
                $this->notifyPlatform("{$org->name} informó una transferencia por el plan {$plan->name}: confírmala en Negocio y planes.");
            }

            return $payment;
        });
    }

    /**
     * Subir de plan: entra ya y el precio nuevo va desde el próximo cobro. Bajar: entra en el próximo cobro
     * (S14-4). Con cobro automático se ajusta el monto en Mercado Pago.
     */
    public function changePlan(Organization $org, Plan $plan, string $cycle, User $by): string
    {
        $current = Plan::find($org->plan_key);
        $upgrade = (float) $plan->price_month > (float) ($current?->price_month ?? 0);
        if ($org->mp_preapproval_id) {
            $this->mp->updateSubscription($org->mp_preapproval_id, ['auto_recurring' => ['transaction_amount' => (float) $plan->price($cycle), 'currency_id' => config('billing.currency')], 'reason' => "Sello de Software · Plan {$plan->name} ({$cycle})"]);
        }
        if ($upgrade) {
            $org->forceFill(['plan_key' => $plan->key, 'pending_plan_key' => null, 'billing_cycle' => $cycle])->save();
            $message = "Listo: ya tienes el plan {$plan->name}. El nuevo precio se cobra desde el próximo cobro.";
        } else {
            $org->forceFill(['pending_plan_key' => $plan->key, 'billing_cycle' => $cycle])->save();
            $message = "El cambio al plan {$plan->name} entra en el próximo cobro".($org->paid_until ? ' ('.$org->paid_until->format('d/m/Y').')' : '').'. Hasta entonces sigues con tu plan actual.';
        }
        $this->context->runForOrg($org->id, fn () => $this->audit->record('billing.plan_change', ($upgrade ? 'Subió' : 'Bajó')." al plan {$plan->name} ({$cycle})", $org));

        return $message;
    }

    /**
     * Aplica un pago aprobado (una sola vez, aunque el aviso llegue repetido): extiende el periodo pagado,
     * deja la cuenta activa, aplica el cambio de plan pendiente y emite el comprobante.
     */
    public function approve(BillingPayment $payment, ?string $gatewayPaymentId, ?string $method, ?User $confirmedBy = null): BillingPayment
    {
        $applied = DB::transaction(function () use ($payment, $gatewayPaymentId, $method, $confirmedBy): ?BillingPayment {
            $org = Organization::whereKey($payment->org_id)->lockForUpdate()->firstOrFail();

            return $this->context->runForOrg($org->id, function () use ($org, $payment, $gatewayPaymentId, $method, $confirmedBy): ?BillingPayment {
                $payment = BillingPayment::whereKey($payment->id)->lockForUpdate()->firstOrFail();
                if ($payment->status === 'aprobado') {
                    return null;
                }
                $today = CarbonImmutable::today();
                $from = $org->paid_until && $org->paid_until->gte($today) ? CarbonImmutable::parse($org->paid_until)->addDay() : $today;
                $to = $from->addMonths($payment->cycle === 'anual' ? 12 : 1)->subDay();
                $payment->fill(['status' => 'aprobado', 'gateway_payment_id' => $gatewayPaymentId ?? $payment->gateway_payment_id, 'method' => $method ?? $payment->method, 'paid_at' => now(), 'period_start' => $from, 'period_end' => $to, 'confirmed_by' => $confirmedBy?->id])->save();

                $plan = $org->pending_plan_key && $payment->kind === 'suscripcion' ? $org->pending_plan_key : $payment->plan_key;
                $org->forceFill([
                    'plan_key' => $plan, 'pending_plan_key' => null, 'billing_state' => 'activa', 'billing_cycle' => $payment->cycle,
                    'paid_until' => $to->toDateString(), 'past_due_since' => null, 'delete_after' => null,
                ])->save();
                $this->audit->record('billing.paid', "Pago aprobado: plan {$payment->plan_name} hasta el ".$to->format('d/m/Y')." ({$payment->currency} {$payment->amount})", $payment);

                return $payment;
            });
        });
        if (! $applied) {
            return $payment->refresh();
        }
        $this->invoices->forPayment($applied);
        $this->notifyAdmins($applied->org_id, "Pago recibido: plan {$applied->plan_name} pagado hasta el ".$applied->period_end->format('d/m/Y').'. Tu comprobante llega por correo.', "paid:{$applied->id}");

        return $applied->refresh();
    }

    /** Aviso de Mercado Pago (S14-4): el aviso solo dice qué cambió; todo se vuelve a leer en Mercado Pago. */
    public function handleNotification(string $type, string $id): void
    {
        match ($type) {
            'payment' => $this->applyGatewayPayment($this->mp->payment($id)),
            'subscription_authorized_payment' => $this->applyAuthorizedPayment($id),
            'subscription_preapproval' => $this->syncSubscription($id),
            default => null,
        };
    }

    /** «Ya pagué, revisar»: lee en Mercado Pago lo pendiente de la organización (en local no llegan avisos). */
    public function sync(Organization $org): void
    {
        $pending = $this->context->runForOrg($org->id, fn () => BillingPayment::where('status', 'pendiente')->whereIn('kind', ['periodo', 'suscripcion'])->get());
        foreach ($pending->where('kind', 'periodo') as $payment) {
            foreach ($this->mp->paymentsFor("tfa-pay-{$payment->id}") as $mpPayment) {
                $this->applyGatewayPayment($mpPayment);
            }
        }
        if ($org->mp_preapproval_id) {
            $this->syncSubscription($org->mp_preapproval_id);
            foreach ($this->mp->paymentsFor("tfa-org-{$org->id}") as $mpPayment) {
                $this->applyGatewayPayment($mpPayment);
            }
        }
    }

    /** S14-6: solo lectura 30 días, se detiene el cobro automático y luego se borra. */
    public function close(Organization $org, User $by, string $reason): void
    {
        if ($org->mp_preapproval_id && $org->mp_preapproval_status !== 'cancelled') {
            try {
                $this->mp->updateSubscription($org->mp_preapproval_id, ['status' => 'cancelled']);
            } catch (RuntimeException) {
                // Se reintenta al día siguiente (tfa:billing-daily) para no dejar la cuenta abierta por un corte.
            }
        }
        $org->forceFill(['billing_state' => 'cerrada', 'closed_at' => now(), 'delete_after' => now()->addDays((int) config('billing.closed_delete_days'))->toDateString(), 'mp_preapproval_status' => 'cancelled'])->save();
        $this->context->runForOrg($org->id, fn () => $this->audit->record('billing.close', 'Cerró la cuenta. Motivo: '.mb_substr($reason, 0, 300), $org));
        $this->notifyAdmins($org->id, 'La cuenta se cerró: queda en solo lectura y se borra el '.$org->delete_after->format('d/m/Y').'. Puedes reactivarla antes desde «Plan y pagos».', 'closed:'.$org->closed_at->toDateString());
        $this->notifyPlatform("{$org->name} cerró su cuenta (se borra el ".$org->delete_after->format('d/m/Y').').');
    }

    /** Reactivar antes del borrado: vuelve al estado que le toca por sus pagos (el cobro automático hay que volver a autorizarlo). */
    public function reopen(Organization $org): void
    {
        if ($org->billing_state !== 'cerrada') {
            throw ValidationException::withMessages(['account' => 'La cuenta no está cerrada.']);
        }
        $today = now()->startOfDay();
        $state = match (true) {
            $org->paid_until && $org->paid_until->gte($today) => 'activa',
            $org->plan_key === 'prueba' && $org->trial_ends_on && $org->trial_ends_on->gte($today) => 'prueba',
            default => 'vencida',
        };
        $org->forceFill(['billing_state' => $state, 'closed_at' => null, 'delete_after' => $state === 'vencida' ? now()->addDays((int) config('billing.expired_delete_days'))->toDateString() : null, 'mp_preapproval_id' => null, 'mp_preapproval_status' => null])->save();
        $this->context->runForOrg($org->id, fn () => $this->audit->record('billing.reopen', 'Reactivó la cuenta', $org));
    }

    /** Devolución (solo superadministrador): Mercado Pago devuelve y se emite la nota de crédito (S14-5). */
    public function refund(BillingPayment $payment, string $reason): BillingPayment
    {
        if ($payment->status !== 'aprobado') {
            throw ValidationException::withMessages(['payment' => 'Solo se devuelve un pago aprobado.']);
        }
        if ($payment->gateway_payment_id) {
            $this->mp->refund($payment->gateway_payment_id);
        }
        $this->context->runForOrg($payment->org_id, function () use ($payment, $reason): void {
            $payment->forceFill(['status' => 'reembolsado'])->save();
            $this->audit->record('billing.refund', "Devolvió el pago del plan {$payment->plan_name} ({$payment->currency} {$payment->amount}). Motivo: ".mb_substr($reason, 0, 300), $payment);
        });
        $original = $this->context->runForOrg($payment->org_id, fn () => BillingInvoice::where('payment_id', $payment->id)->where('type', '!=', 'nota_credito')->first());
        if ($original && in_array($original->status, ['aceptado', 'observado'], true)) {
            $this->invoices->creditNote($original, $reason);
        }

        return $payment->refresh();
    }

    /**
     * Tarea diaria (tfa:billing-daily): avisos de prueba, pasos a atrasada y solo lectura, avisos de borrado.
     *
     * @return array{trial_warned: int, expired: int, past_due: int, read_only: int, delete_warned: int, to_delete: list<string>}
     */
    public function daily(): array
    {
        $out = ['trial_warned' => 0, 'expired' => 0, 'past_due' => 0, 'read_only' => 0, 'delete_warned' => 0, 'to_delete' => []];
        $today = CarbonImmutable::today();
        $orgs = $this->context->runAsSystem(fn () => Organization::where('kind', 'saas')->whereNotNull('billing_state')->get());
        foreach ($orgs as $org) {
            $trialEnd = $org->trial_ends_on ? CarbonImmutable::parse($org->trial_ends_on) : null;
            if ($org->billing_state === 'prueba' && $trialEnd) {
                $left = (int) $today->diffInDays($trialEnd, false);
                if ($left < 0) {
                    $this->toReadOnly($org, 'La prueba gratuita terminó. La cuenta queda en solo lectura: elige un plan en «Plan y pagos» para seguir.');
                    $out['expired']++;
                } elseif ($left === (int) config('billing.trial_warn_days') || $left === 0) {
                    $out['trial_warned'] += $this->notifyAdmins($org->id, $left === 0 ? 'Hoy es el último día de tu prueba gratuita. Elige un plan para no pasar a solo lectura.' : "Tu prueba gratuita termina en {$left} días (".$trialEnd->format('d/m/Y').'). Elige un plan para seguir sin cortes.', "trial:{$left}:".$trialEnd->toDateString()) > 0 ? 1 : 0;
                }
            }
            if ($org->billing_state === 'activa' && $org->paid_until && $today->gt(CarbonImmutable::parse($org->paid_until))) {
                $org->forceFill(['billing_state' => 'atrasada', 'past_due_since' => CarbonImmutable::parse($org->paid_until)->addDay()->toDateString()])->save();
                $this->notifyAdmins($org->id, 'No pudimos cobrar tu plan. Mercado Pago lo reintentará; también puedes pagar en «Plan y pagos». A los '.config('billing.grace_days').' días sin pago la cuenta pasa a solo lectura.', 'pastdue:'.$org->past_due_since->toDateString());
                $this->notifyPlatform("{$org->name} tiene el pago atrasado desde el ".$org->past_due_since->format('d/m/Y').'.');
                $out['past_due']++;
            }
            if ($org->billing_state === 'atrasada' && $org->past_due_since && $today->gte(CarbonImmutable::parse($org->past_due_since)->addDays((int) config('billing.grace_days')))) {
                $this->toReadOnly($org, 'Pasaron '.config('billing.grace_days').' días sin pago: la cuenta queda en solo lectura. Paga en «Plan y pagos» y todo vuelve a funcionar al instante.');
                $out['read_only']++;
            }
            if (in_array($org->billing_state, ['vencida', 'cerrada'], true) && $org->delete_after) {
                $days = (int) $today->diffInDays(CarbonImmutable::parse($org->delete_after), false);
                if ($days <= 0) {
                    $out['to_delete'][] = $org->id;
                } elseif (in_array($days, config('billing.expired_warn_days'), true)) {
                    $out['delete_warned'] += $this->notifyAdmins($org->id, "Los datos de la organización se borrarán en {$days} días (".$org->delete_after->format('d/m/Y').'). Exporta lo que necesites o elige un plan para conservarlos.', "delete:{$days}:".$org->delete_after->toDateString(), true) > 0 ? 1 : 0;
                }
            }
            if ($org->billing_state === 'cerrada' && $org->mp_preapproval_id && $org->mp_preapproval_status !== 'cancelled') {
                try {
                    $this->mp->updateSubscription($org->mp_preapproval_id, ['status' => 'cancelled']);
                    $org->forceFill(['mp_preapproval_status' => 'cancelled'])->save();
                } catch (RuntimeException) {
                    // Se vuelve a intentar mañana.
                }
            }
            $this->warnLimits($org);
        }
        $this->context->runAsSystem(fn () => BillingPayment::where('status', 'pendiente')->whereNotNull('expires_at')->where('expires_at', '<', now())->update(['status' => 'vencido']));

        return $out;
    }

    /** S14-3: aviso al administrador al pasar el 80 % de un límite (una vez por recurso y mes). */
    public function warnLimits(Organization $org): void
    {
        if (! $org->isBilled() || $org->isReadOnly()) {
            return;
        }
        foreach (app(PlanLimits::class)->summary($org) as $row) {
            if ($row['percent'] !== null && $row['percent'] >= (int) config('billing.warn_percent')) {
                $this->notifyAdmins($org->id, "Tu organización usa el {$row['percent']} % de {$row['label']} de su plan ({$row['used']} de {$row['limit']}). Al 100 % solo se bloquea crear lo nuevo.", "limit:{$row['key']}:".now()->format('Y-m'));
            }
        }
    }

    /** @return list<string> correos de los administradores activos de la organización */
    public function adminEmails(string $orgId): array
    {
        return $this->context->runAsSystem(fn () => User::whereIn('id', $this->adminIds($orgId))->where('status', 'activo')->pluck('email')->all());
    }

    /** @return list<int> */
    public function adminIds(string $orgId): array
    {
        return $this->context->runAsSystem(fn () => Membership::where('org_id', $orgId)->where('status', 'activa')
            ->whereHas('role', fn ($q) => $q->withoutGlobalScopes()->where('key', 'admin'))->pluck('user_id')->all());
    }

    private function toReadOnly(Organization $org, string $message): void
    {
        $org->forceFill(['billing_state' => 'vencida', 'delete_after' => now()->addDays((int) config('billing.expired_delete_days'))->toDateString()])->save();
        $this->context->runForOrg($org->id, fn () => $this->audit->record('billing.read_only', $message, $org));
        $this->notifyAdmins($org->id, $message.' Si no hay pago, los datos se borran el '.$org->delete_after->format('d/m/Y').'.', 'readonly:'.now()->toDateString(), true);
    }

    private function applyGatewayPayment(?array $mp): void
    {
        $reference = (string) ($mp['external_reference'] ?? '');
        if (! $mp || $reference === '') {
            return;
        }
        if (preg_match('/^tfa-pay-(\d+)$/', $reference, $m)) {
            $payment = $this->context->runAsSystem(fn () => BillingPayment::find((int) $m[1]));
            if (! $payment || $payment->kind !== 'periodo') {
                return;
            }
            $this->applyStatus($payment, $mp);

            return;
        }
        if (preg_match('/^tfa-org-([0-9a-f-]{36})$/', $reference, $m)) {
            $this->recordSubscriptionCharge($m[1], $mp);
        }
    }

    private function applyAuthorizedPayment(string $id): void
    {
        $charge = $this->mp->authorizedPayment($id);
        $paymentId = (string) ($charge['payment']['id'] ?? '');
        $preapproval = (string) ($charge['preapproval_id'] ?? '');
        if ($paymentId === '' || $preapproval === '') {
            return;
        }
        $org = $this->context->runAsSystem(fn () => Organization::where('mp_preapproval_id', $preapproval)->first());
        $mp = $this->mp->payment($paymentId);
        if ($org && $mp) {
            $this->recordSubscriptionCharge($org->id, $mp);
        }
    }

    /** Cada cobro de la suscripción es un pago propio (idempotente por el id de Mercado Pago). */
    private function recordSubscriptionCharge(string $orgId, array $mp): void
    {
        $org = $this->context->runAsSystem(fn () => Organization::find($orgId));
        if (! $org) {
            return;
        }
        $payment = $this->context->runForOrg($orgId, function () use ($org, $mp): BillingPayment {
            $existing = BillingPayment::where('gateway_payment_id', (string) $mp['id'])->first()
                ?? BillingPayment::where('kind', 'suscripcion')->where('status', 'pendiente')->where('gateway_ref', $org->mp_preapproval_id)->first();
            if ($existing) {
                return $existing;
            }
            $plan = Plan::find($org->pending_plan_key ?: $org->plan_key) ?? Plan::find('profesional');

            return BillingPayment::create([
                'kind' => 'suscripcion', 'plan_key' => $plan->key, 'plan_name' => $plan->name, 'cycle' => $org->billing_cycle,
                'amount' => number_format((float) ($mp['transaction_amount'] ?? 0), 2, '.', ''), 'currency' => (string) ($mp['currency_id'] ?? 'PEN'),
                'status' => 'pendiente', 'gateway_ref' => $org->mp_preapproval_id, 'invoice_type' => strlen((string) $org->ruc) === 11 ? 'factura' : 'boleta',
            ]);
        });
        $this->applyStatus($payment, $mp);
    }

    private function applyStatus(BillingPayment $payment, array $mp): void
    {
        $status = (string) ($mp['status'] ?? '');
        if ($status === 'approved') {
            // El monto cobrado debe ser el pedido: un pago por menos no activa nada.
            if ((float) ($mp['transaction_amount'] ?? 0) + 0.001 < (float) $payment->amount || ($mp['currency_id'] ?? 'PEN') !== $payment->currency) {
                $this->context->runForOrg($payment->org_id, fn () => $this->audit->record('billing.amount_mismatch', "Mercado Pago informó un pago por un monto distinto al pedido ({$payment->amount})", $payment));

                return;
            }
            $this->approve($payment, (string) $mp['id'], MercadoPago::method($mp));
        } elseif (in_array($status, ['rejected', 'cancelled'], true) && $payment->status === 'pendiente') {
            $this->context->runForOrg($payment->org_id, function () use ($payment, $mp): void {
                $payment->forceFill(['status' => 'rechazado', 'gateway_payment_id' => $payment->gateway_payment_id ?? (string) $mp['id'], 'method' => MercadoPago::method($mp)])->save();
            });
            if ($payment->kind === 'suscripcion') {
                $this->notifyAdmins($payment->org_id, 'Mercado Pago rechazó el cobro de tu plan. Lo reintentará; revisa tu medio de pago.', 'rejected:'.$mp['id']);
            }
        } elseif (in_array($status, ['refunded', 'charged_back'], true) && $payment->status === 'aprobado') {
            $this->context->runForOrg($payment->org_id, fn () => $payment->forceFill(['status' => 'reembolsado'])->save());
        }
    }

    private function syncSubscription(string $id): void
    {
        $sub = $this->mp->subscription($id);
        if (! $sub) {
            return;
        }
        $this->context->runAsSystem(fn () => Organization::where('mp_preapproval_id', $id)->update(['mp_preapproval_status' => mb_substr((string) ($sub['status'] ?? ''), 0, 20)]));
    }

    /** Pagos pendientes vencidos de la organización: no bloquean pedir otro. */
    private function expireOld(Organization $org): void
    {
        $this->context->runForOrg($org->id, fn () => BillingPayment::where('status', 'pendiente')->whereNotNull('expires_at')->where('expires_at', '<', now())->update(['status' => 'vencido']));
    }

    private function notifyAdmins(string $orgId, string $title, string $key, bool $urgent = false): int
    {
        return $this->context->runForOrg($orgId, fn () => $this->notifier->send($this->adminIds($orgId), 'billing', $title, '/plan-y-pagos', null, $urgent, 'billing:'.$key, $orgId));
    }

    /** Aviso por correo al superadministrador (transferencias por confirmar, atrasos, cierres). */
    private function notifyPlatform(string $line): void
    {
        $emails = $this->context->runAsSystem(fn () => User::where('is_platform_admin', true)->where('status', 'activo')->pluck('email'));
        foreach ($emails as $email) {
            try {
                Mail::to($email)->send(new NoticeMail('Sello de Software · Negocio', 'Novedad de cobros', [$line], 'Ver Negocio y planes', rtrim((string) config('app.frontend_url'), '/').'/plataforma/negocio'));
            } catch (Throwable) {
                // El aviso no debe frenar el cobro.
            }
        }
    }
}

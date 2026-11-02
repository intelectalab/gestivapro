<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\BillingInvoice;
use App\Models\BillingPayment;
use App\Models\LegalDocument;
use App\Models\Organization;
use App\Models\OrgConsent;
use App\Models\Plan;
use App\Support\Audit\AuditLogger;
use App\Support\Auth\MfaService;
use App\Support\Billing\Billing;
use App\Support\Billing\BillingConfig;
use App\Support\Billing\DataExport;
use App\Support\Billing\MercadoPago;
use App\Support\Billing\PlanLimits;
use App\Support\Billing\Signups;
use App\Support\Tenancy\OrgContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use RuntimeException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * «Plan, pagos y cuenta» de una organización SaaS (S14-3 a S14-6). Lo usa el administrador
 * (settings_manage). Sigue abierto aunque la cuenta esté en solo lectura: es por donde se paga.
 */
class BillingController extends Controller
{
    public function __construct(
        private readonly OrgContext $context,
        private readonly Billing $billing,
        private readonly PlanLimits $limits,
        private readonly AuditLogger $audit,
    ) {}

    public function show(MercadoPago $mp): JsonResponse
    {
        $org = $this->org();
        $plan = $this->limits->planFor($org);
        $payments = BillingPayment::orderByDesc('id')->limit(50)->get();
        $invoices = BillingInvoice::orderByDesc('id')->limit(50)->get()->keyBy('payment_id');

        return response()->json(['data' => [
            'org' => [
                'name' => $org->name, 'ruc' => $org->ruc, 'billing_name' => $org->billing_name, 'billing_address' => $org->billing_address,
                'billing_email' => $org->billing_email, 'billing_dni' => $org->billing_dni,
            ],
            'state' => $org->billing_state, 'state_label' => Organization::BILLING_STATES[$org->billing_state] ?? null, 'read_only' => $org->isReadOnly(),
            'plan' => ['key' => $plan->key, 'name' => $plan->name], 'cycle' => $org->billing_cycle,
            'pending_plan' => $org->pending_plan_key ? Plan::find($org->pending_plan_key)?->name : null,
            'trial_ends_on' => $org->trial_ends_on?->toDateString(), 'paid_until' => $org->paid_until?->toDateString(),
            'past_due_since' => $org->past_due_since?->toDateString(), 'delete_after' => $org->delete_after?->toDateString(),
            'grace_days' => (int) config('billing.grace_days'),
            'auto_charge' => $org->mp_preapproval_id && $org->mp_preapproval_status === 'authorized',
            'usage' => $this->limits->summary($org), 'warn_percent' => (int) config('billing.warn_percent'),
            'plans' => Plan::where('public', true)->orderBy('sort')->get()->map(fn (Plan $p) => [
                'key' => $p->key, 'name' => $p->name, 'price_month' => $p->price_month, 'price_year' => $p->price_year,
                'limits' => $p->limits, 'features' => collect(Plan::FEATURES)->filter(fn ($l, $k) => $p->includes($k))->values(),
            ]),
            'limit_names' => Plan::LIMITS,
            'gateway' => ['configured' => $mp->configured(), 'sandbox' => $mp->sandbox()],
            // Apagada: los pagos no generan comprobante («se emitirá cuando se active la facturación electrónica»).
            'invoicing_on' => BillingConfig::invoicingOn(),
            'transfer_instructions' => (string) BillingConfig::mercadoPago()['transfer_instructions'],
            'payments' => $payments->map(fn (BillingPayment $p) => $this->paymentRow($p, $invoices->get($p->id))),
            'credit_notes' => BillingInvoice::where('type', 'nota_credito')->orderByDesc('id')->get()->map(fn (BillingInvoice $i) => $this->invoiceRow($i)),
            'consents' => OrgConsent::orderBy('id')->get()->map(fn (OrgConsent $c) => ['kind' => LegalDocument::KINDS[$c->kind] ?? $c->kind, 'version' => $c->version, 'accepted_at' => $c->accepted_at->toIso8601String()]),
        ]]);
    }

    /** Datos para el comprobante: razón social, RUC (factura) o DNI (boleta), dirección y correo. */
    public function updateDetails(Request $request): JsonResponse
    {
        $data = $request->validate([
            'billing_name' => ['required', 'string', 'min:2', 'max:150'],
            'ruc' => ['nullable', 'string', 'regex:/^\d{11}$/'],
            'billing_dni' => ['nullable', 'string', 'regex:/^\d{8}$/'],
            'billing_address' => ['nullable', 'string', 'max:255'],
            'billing_email' => ['required', 'email', 'max:255'],
        ], ['ruc.regex' => 'El RUC tiene 11 dígitos.', 'billing_dni.regex' => 'El DNI tiene 8 dígitos.']);
        $org = $this->org();
        if (($data['ruc'] ?? null) && ! Signups::validRuc($data['ruc'])) {
            return response()->json(['message' => 'Ese RUC no es válido.', 'errors' => ['ruc' => ['Revisa el RUC: el dígito verificador no coincide.']]], 422);
        }
        if (($data['ruc'] ?? null) && $data['ruc'] !== $org->ruc && Organization::withTrashed()->where('ruc', $data['ruc'])->whereKeyNot($org->id)->exists()) {
            return response()->json(['message' => 'Ese RUC ya tiene otra cuenta.', 'errors' => ['ruc' => ['Ese RUC ya tiene otra cuenta.']]], 422);
        }
        $before = $org->only(array_keys($data));
        $org->forceFill($data)->save();
        $this->audit->record('billing.details', 'Cambió los datos de facturación', $org, $before, $org->only(array_keys($data)));

        return response()->json(['message' => 'Datos de facturación guardados.']);
    }

    /** Elegir plan y forma de pago. Con cobro automático vigente, solo se cambia el plan. */
    public function pay(Request $request): JsonResponse
    {
        $data = $request->validate([
            'plan' => ['required', 'string', Rule::exists('plans', 'key')->where('public', true)],
            'cycle' => ['required', Rule::in(['mensual', 'anual'])],
            'mode' => ['required', Rule::in(['suscripcion', 'periodo', 'transferencia'])],
            'invoice_type' => ['required', Rule::in(['factura', 'boleta'])],
            'note' => ['nullable', 'required_if:mode,transferencia', 'string', 'max:500'],
        ], ['plan.exists' => 'Elige un plan de la lista.', 'note.required_if' => 'Escribe el número de operación o el detalle de la transferencia.']);
        $org = $this->org();
        $plan = Plan::findOrFail($data['plan']);

        try {
            if ($data['mode'] === 'suscripcion' && $org->mp_preapproval_id && $org->mp_preapproval_status === 'authorized') {
                return response()->json(['message' => $this->billing->changePlan($org, $plan, $data['cycle'], $request->user())]);
            }
            $payment = $this->billing->request($org, $plan, $data['cycle'], $data['mode'], $data['invoice_type'], $request->user(), $data['note'] ?? null);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json([
            'data' => ['id' => $payment->id, 'checkout_url' => $payment->checkout_url],
            'message' => $data['mode'] === 'transferencia'
                ? 'Registramos tu transferencia. Te avisaremos cuando la confirmemos y llegará tu comprobante.'
                : 'Te llevamos a Mercado Pago para completar el pago.',
        ], 201);
    }

    /** «Ya pagué, revisar»: vuelve a leer en Mercado Pago lo pendiente. */
    public function sync(): JsonResponse
    {
        $org = $this->org();
        try {
            $this->billing->sync($org);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
        $org->refresh();

        return response()->json(['message' => match ($org->billing_state) {
            'activa' => 'Pago confirmado. Tu plan está activo hasta el '.$org->paid_until?->format('d/m/Y').'.',
            default => 'Todavía no vemos el pago en Mercado Pago. Si acabas de pagar, espera un minuto y vuelve a revisar.',
        }]);
    }

    public function cancelPending(int $payment): JsonResponse
    {
        $model = BillingPayment::where('status', 'pendiente')->findOrFail($payment);
        $model->forceFill(['status' => 'vencido'])->save();
        $this->audit->record('billing.cancel_pending', "Canceló el pago pendiente del plan {$model->plan_name}", $model);

        return response()->json(['message' => 'Pago pendiente cancelado.']);
    }

    public function invoiceFile(int $invoice, string $kind): StreamedResponse|JsonResponse
    {
        $model = BillingInvoice::findOrFail($invoice);
        $path = $model->{"{$kind}_path"};
        if (! $path || ! Storage::disk('local')->exists($path)) {
            return response()->json(['message' => 'Ese archivo todavía no está disponible.'], 404);
        }

        return Storage::disk('local')->download($path, $model->code().($kind === 'pdf' ? '.pdf' : "-{$kind}.zip"), ['Content-Type' => $kind === 'pdf' ? 'application/pdf' : 'application/zip']);
    }

    /** S14-6: exportar todo (segundo factor obligatorio). */
    public function export(Request $request, MfaService $mfa, DataExport $export): BinaryFileResponse|JsonResponse
    {
        if ($problem = $this->checkMfa($request, $mfa, 'billing.export_mfa_failed', 'exportar los datos')) {
            return $problem;
        }
        $org = $this->org();
        $path = $export->build($org->id);
        $this->audit->record('billing.export', 'Exportó todos los datos de la organización', $org, null, ['bytes' => filesize($path)]);

        return response()->download($path, 'sello-de-software-'.$org->slug.'-'.now()->format('Ymd-His').'.zip', ['Content-Type' => 'application/zip'])->deleteFileAfterSend();
    }

    /** S14-6: cerrar la cuenta (segundo factor y motivo). */
    public function close(Request $request, MfaService $mfa): JsonResponse
    {
        $request->validate(['reason' => ['required', 'string', 'min:5', 'max:500']], ['reason.required' => 'Cuéntanos el motivo.']);
        if ($problem = $this->checkMfa($request, $mfa, 'billing.close_mfa_failed', 'cerrar la cuenta')) {
            return $problem;
        }
        $org = $this->org();
        if ($org->billing_state === 'cerrada') {
            return response()->json(['message' => 'La cuenta ya está cerrada.'], 422);
        }
        $this->billing->close($org, $request->user(), $request->input('reason'));

        return response()->json(['message' => 'Cuenta cerrada. Queda en solo lectura y se borra el '.$org->refresh()->delete_after->format('d/m/Y').'.']);
    }

    public function reopen(): JsonResponse
    {
        $org = $this->org();
        $this->billing->reopen($org);
        $org->refresh();

        return response()->json(['message' => $org->billing_state === 'vencida' ? 'Cuenta reactivada. Elige un plan para salir de solo lectura.' : 'Cuenta reactivada.']);
    }

    private function org(): Organization
    {
        $orgId = $this->context->orgId();
        $org = $this->context->runAsSystem(fn () => Organization::find($orgId)); // en modo sistema orgId() es nulo: se lee antes
        if (! $org || ! $org->isBilled()) {
            abort(response()->json(['message' => 'Esta organización no tiene plan de pago.'], 404));
        }

        return $org;
    }

    private function checkMfa(Request $request, MfaService $mfa, string $action, string $what): ?JsonResponse
    {
        $data = $request->validate(['code' => ['required', 'string', 'max:20']], ['code.required' => 'Escribe el código de tu app autenticadora.']);
        $user = $request->user();
        if ($user->mfa?->enabled_at === null) {
            return response()->json(['message' => "Para {$what} activa el segundo factor en Mi cuenta.", 'errors' => ['code' => ['Activa el segundo factor en Mi cuenta.']]], 422);
        }
        if (! $mfa->verifyLogin($user, $data['code'])) {
            $this->audit->record($action, "Código de segundo factor incorrecto al {$what}");

            return response()->json(['message' => 'El código del segundo factor no es correcto.', 'errors' => ['code' => ['El código no es correcto o ya se usó.']]], 422);
        }

        return null;
    }

    private function paymentRow(BillingPayment $p, ?BillingInvoice $invoice): array
    {
        return [
            'id' => $p->id, 'kind' => BillingPayment::KINDS[$p->kind], 'plan' => $p->plan_name, 'cycle' => $p->cycle,
            'amount' => $p->amount, 'currency' => $p->currency, 'status' => $p->status, 'status_label' => BillingPayment::STATUSES[$p->status],
            'method' => $p->method ? BillingPayment::METHODS[$p->method] ?? $p->method : null,
            'period' => $p->period_start ? $p->period_start->format('d/m/Y').' – '.$p->period_end?->format('d/m/Y') : null,
            'paid_at' => $p->paid_at?->toIso8601String(), 'created_at' => $p->created_at->toIso8601String(),
            'checkout_url' => $p->status === 'pendiente' ? $p->checkout_url : null,
            'invoice' => $invoice ? $this->invoiceRow($invoice) : null,
        ];
    }

    private function invoiceRow(BillingInvoice $i): array
    {
        return [
            'id' => $i->id, 'type' => BillingInvoice::TYPES[$i->type], 'code' => $i->code(), 'total' => $i->total, 'currency' => $i->currency,
            'status' => $i->status, 'status_label' => BillingInvoice::STATUSES[$i->status], 'issued_on' => $i->issued_on->toDateString(),
            'pdf' => (bool) $i->pdf_path, 'xml' => (bool) $i->xml_path, 'cdr' => (bool) $i->cdr_path,
        ];
    }
}

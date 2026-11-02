<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\BillingInvoice;
use App\Models\BillingPayment;
use App\Models\LegalDocument;
use App\Models\Organization;
use App\Models\Plan;
use App\Support\Audit\AuditLogger;
use App\Support\Billing\Billing;
use App\Support\Billing\BillingConfig;
use App\Support\Billing\Invoices;
use App\Support\Billing\MercadoPago;
use App\Support\Billing\Mifact;
use App\Support\Billing\PlanLimits;
use App\Support\Billing\Signups;
use App\Support\Ops\Health;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use RuntimeException;

/**
 * Plataforma › Negocio y planes (S14, solo superadministrador; el middleware «platform» ya corre en modo
 * sistema): métricas del negocio, estado del servicio, planes y límites, organizaciones que requieren
 * atención, transferencias por confirmar, devoluciones, registro público y textos legales.
 */
class PlatformBillingController extends Controller
{
    public function __construct(private readonly AuditLogger $audit, private readonly Billing $billing) {}

    public function show(Health $health, MercadoPago $mp, Mifact $mifact, PlanLimits $limits): JsonResponse
    {
        $saas = Organization::where('kind', 'saas')->whereNotNull('billing_state')->get();
        $since = now()->subDays(90);
        $trials = Organization::where('kind', 'saas')->whereNotNull('trial_ends_on')->where('created_at', '>=', $since)->get();
        $converted = $trials->filter(fn (Organization $o) => BillingPayment::where('org_id', $o->id)->where('status', 'aprobado')->exists())->count();
        $month = BillingPayment::where('status', 'aprobado')->where('paid_at', '>=', now()->startOfMonth())->sum('amount');
        $refunded = BillingPayment::where('status', 'reembolsado')->where('paid_at', '>=', now()->startOfMonth())->count();
        $databaseOk = (bool) ($health->checks()[0]['ok'] ?? false); // el primero es siempre la base de datos

        $attention = [];
        foreach ($saas as $o) {
            $row = match ($o->billing_state) {
                'atrasada' => ['Pago atrasado', $o->past_due_since, 'Pasa a solo lectura el '.$o->past_due_since?->copy()->addDays((int) config('billing.grace_days'))->format('d/m/Y').' si no paga'],
                // Pasó a solo lectura 90 días antes de la fecha de borrado.
                'vencida' => ['Solo lectura', $o->delete_after?->copy()->subDays((int) config('billing.expired_delete_days')), 'Se borra el '.$o->delete_after?->format('d/m/Y')],
                'cerrada' => ['Cuenta cerrada', $o->closed_at, 'Se borra el '.$o->delete_after?->format('d/m/Y')],
                'prueba' => $o->trial_ends_on && $o->trial_ends_on->lte(now()->addDays((int) config('billing.trial_warn_days'))) ? ['Prueba por vencer', $o->trial_ends_on, 'Pasa a solo lectura el '.$o->trial_ends_on->copy()->addDay()->format('d/m/Y')] : null,
                default => null,
            };
            if (! $row && ! $o->isReadOnly()) {
                foreach ($limits->summary($o) as $u) {
                    if ($u['percent'] !== null && $u['percent'] >= (int) config('billing.warn_percent')) {
                        $row = ["Al {$u['percent']} % de {$u['label']}", now(), 'Aviso enviado al administrador'];
                        break;
                    }
                }
            }
            if ($row) {
                $attention[] = ['org' => $o->name, 'org_id' => $o->id, 'situation' => $row[0], 'since' => $row[1]?->toDateString(), 'next' => $row[2]];
            }
        }

        return response()->json(['data' => [
            'metrics' => [
                'paying' => $saas->where('billing_state', 'activa')->count() + $saas->where('billing_state', 'atrasada')->count(),
                'trial' => $saas->where('billing_state', 'prueba')->count(),
                'conversion' => $trials->count() ? (int) round($converted * 100 / $trials->count()) : null,
                'past_due' => $saas->where('billing_state', 'atrasada')->count(),
                'read_only' => $saas->whereIn('billing_state', ['vencida', 'cerrada'])->count(),
                'month_income' => number_format((float) $month, 2, '.', ''),
                'month_refunds' => $refunded,
                'currency' => config('billing.currency'),
            ],
            'service' => [
                ['name' => 'Aplicación y API', 'state' => 'ok'],
                ['name' => 'Base de datos', 'state' => $databaseOk ? 'ok' : 'falla'],
                ['name' => 'Pasarela de pago (Mercado Pago)', 'state' => $mp->configured() ? ($mp->sandbox() ? 'prueba' : 'ok') : 'sin_configurar'],
                // Apagada de fábrica (decisión del 01/11/2026): se activa al final, antes de cobrar a clientes reales.
                ['name' => 'Facturación electrónica (Mifact)', 'state' => $mifact->configured() ? (str_contains((string) BillingConfig::mifact()['base_url'], 'demo.') ? 'prueba' : 'ok') : 'apagada'],
                ['name' => 'Comprobantes por reenviar', 'state' => BillingInvoice::whereIn('status', ['pendiente', 'enviado'])->count() ? 'pendiente' : 'ok', 'count' => BillingInvoice::whereIn('status', ['pendiente', 'enviado'])->count()],
            ],
            'plans' => Plan::orderBy('sort')->get()->map(fn (Plan $p) => $p->only(['key', 'name', 'price_month', 'price_year', 'limits', 'features', 'public']) + ['orgs' => Organization::where('kind', 'saas')->where('plan_key', $p->key)->count()]),
            'limit_names' => Plan::LIMITS, 'feature_names' => Plan::FEATURES,
            'attention' => $attention,
            'transfers' => BillingPayment::where('kind', 'transferencia')->where('status', 'pendiente')->orderBy('id')->get()->map(fn (BillingPayment $p) => [
                'id' => $p->id, 'org' => Organization::find($p->org_id)?->name, 'plan' => $p->plan_name, 'cycle' => $p->cycle, 'amount' => $p->amount, 'note' => $p->note, 'created_at' => $p->created_at->toIso8601String(),
            ]),
            'payments' => BillingPayment::where('status', 'aprobado')->orWhere('status', 'reembolsado')->orderByDesc('paid_at')->limit(30)->get()->map(fn (BillingPayment $p) => [
                'id' => $p->id, 'org' => Organization::find($p->org_id)?->name, 'plan' => $p->plan_name, 'amount' => $p->amount, 'status' => $p->status,
                'method' => $p->method ? BillingPayment::METHODS[$p->method] ?? $p->method : null, 'paid_at' => $p->paid_at?->toIso8601String(),
                'invoice' => BillingInvoice::where('payment_id', $p->id)->where('type', '!=', 'nota_credito')->first()?->only(['id', 'status']),
            ]),
            'invoices_pending' => BillingInvoice::whereIn('status', ['pendiente', 'enviado', 'rechazado'])->orderBy('id')->get()->map(fn (BillingInvoice $i) => ['id' => $i->id, 'code' => $i->code(), 'org' => Organization::find($i->org_id)?->name, 'status' => $i->status, 'status_label' => BillingInvoice::STATUSES[$i->status], 'message' => $i->sunat_message, 'attempts' => $i->attempts]),
            'signup' => ['enabled' => Signups::enabled()],
            'legal' => LegalDocument::orderBy('kind')->orderByDesc('id')->get()->groupBy('kind')->map(fn ($docs, $kind) => ['kind' => $kind, 'name' => LegalDocument::KINDS[$kind] ?? $kind, 'version' => $docs->first()->version, 'body' => $docs->first()->body, 'updated_at' => $docs->first()->created_at->toIso8601String()])->values(),
            'invoicing_on' => BillingConfig::invoicingOn(),
            'transfer_instructions' => (string) BillingConfig::mercadoPago()['transfer_instructions'],
        ]]);
    }

    /** Precios (con IGV), límites (vacío = sin límite), módulos y si se ofrece al público. */
    public function updatePlan(Request $request, string $plan): JsonResponse
    {
        $model = Plan::findOrFail($plan);
        $rules = [
            'name' => ['required', 'string', 'min:2', 'max:60'],
            'price_month' => ['nullable', 'numeric', 'min:0', 'max:999999'],
            'price_year' => ['nullable', 'numeric', 'min:0', 'max:9999999'],
            'public' => ['required', 'boolean'],
            'limits' => ['required', 'array'],
            'features' => ['required', 'array'],
        ];
        foreach (array_keys(Plan::LIMITS) as $k) {
            $rules["limits.{$k}"] = ['nullable', 'integer', 'min:0', 'max:1000000'];
        }
        foreach (array_keys(Plan::FEATURES) as $k) {
            $rules["features.{$k}"] = ['required', 'boolean'];
        }
        $data = $request->validate($rules);
        if (in_array($model->key, ['prueba', 'interno'], true) && $data['public']) {
            return response()->json(['message' => 'La prueba y el uso interno no se ofrecen en «Elige tu plan».'], 422);
        }
        $before = $model->only(['name', 'price_month', 'price_year', 'public', 'limits', 'features']);
        $model->fill([
            'name' => $data['name'], 'price_month' => $data['price_month'], 'price_year' => $data['price_year'], 'public' => $data['public'],
            'limits' => array_map(fn ($v) => $v === null ? null : (int) $v, array_intersect_key($data['limits'] + array_fill_keys(array_keys(Plan::LIMITS), null), Plan::LIMITS)),
            'features' => array_map('boolval', array_intersect_key($data['features'], Plan::FEATURES)),
        ])->save();
        $this->audit->record('platform.plan', "Cambió el plan {$model->name}", null, $before, $model->only(array_keys($before)));

        return response()->json(['message' => "Plan {$model->name} guardado. Los cobros automáticos vigentes mantienen su precio hasta que la organización cambie de plan."]);
    }

    public function updateSignup(Request $request): JsonResponse
    {
        $data = $request->validate(['enabled' => ['required', 'boolean']]);
        Signups::setEnabled($data['enabled'], $request->user()->id);
        $this->audit->record('platform.signup', $data['enabled'] ? 'Abrió el registro público' : 'Cerró el registro público');

        return response()->json(['message' => $data['enabled'] ? 'Registro público abierto.' : 'Registro público cerrado.']);
    }

    /** Nueva versión de un texto legal: desde ahora se acepta esa versión (las aceptaciones anteriores se conservan). */
    public function storeLegal(Request $request): JsonResponse
    {
        $data = $request->validate([
            'kind' => ['required', Rule::in(array_keys(LegalDocument::KINDS))],
            'version' => ['required', 'string', 'max:10', 'regex:/^\d+(\.\d+){0,2}$/'],
            'body' => ['required', 'string', 'min:50', 'max:100000'],
        ], ['version.regex' => 'La versión es un número como 1.1 o 2.0.']);
        if (LegalDocument::where('kind', $data['kind'])->where('version', $data['version'])->exists()) {
            return response()->json(['message' => 'Esa versión ya existe: usa un número nuevo.', 'errors' => ['version' => ['Esa versión ya existe.']]], 422);
        }
        LegalDocument::create($data + ['created_by' => $request->user()->id]);
        $this->audit->record('platform.legal', 'Publicó la versión '.$data['version'].' de '.LegalDocument::KINDS[$data['kind']]);

        return response()->json(['message' => 'Texto publicado. Los registros nuevos aceptan esta versión.'], 201);
    }

    /** Confirmar una transferencia: el pago queda aprobado y sale el comprobante. */
    public function confirmTransfer(Request $request, int $payment): JsonResponse
    {
        $model = BillingPayment::where('kind', 'transferencia')->where('status', 'pendiente')->findOrFail($payment);
        $this->billing->approve($model, null, 'transferencia', $request->user());

        return response()->json(['message' => 'Transferencia confirmada. La organización quedó activa y se emitió su comprobante.']);
    }

    public function rejectTransfer(Request $request, int $payment): JsonResponse
    {
        $model = BillingPayment::where('kind', 'transferencia')->where('status', 'pendiente')->findOrFail($payment);
        $model->forceFill(['status' => 'rechazado'])->save();
        $this->audit->record('platform.transfer_reject', 'Rechazó la transferencia informada por el plan '.$model->plan_name, $model);

        return response()->json(['message' => 'Transferencia marcada como no recibida.']);
    }

    public function refund(Request $request, int $payment): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:10', 'max:250']], ['reason.min' => 'Escribe el motivo (al menos 10 caracteres): va en la nota de crédito.']);
        $model = BillingPayment::findOrFail($payment);
        try {
            $this->billing->refund($model, $data['reason']);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['message' => 'Pago devuelto. Se emitió la nota de crédito.']);
    }

    public function retryInvoice(int $invoice, Invoices $invoices): JsonResponse
    {
        $model = BillingInvoice::whereIn('status', ['pendiente', 'enviado'])->findOrFail($invoice);
        $invoices->trySend($model);
        $model->refresh();

        return response()->json(['message' => "Comprobante {$model->code()}: ".BillingInvoice::STATUSES[$model->status].($model->sunat_message ? " · {$model->sunat_message}" : '')]);
    }

    /** Alargar la prueba de una organización (por ejemplo, una demostración que necesita más días). */
    public function extendTrial(Request $request, Organization $organization): JsonResponse
    {
        $data = $request->validate(['days' => ['required', 'integer', 'min:1', 'max:60']]);
        if ($organization->billing_state !== 'prueba' && $organization->billing_state !== 'vencida') {
            return response()->json(['message' => 'Solo se alarga una prueba en curso o vencida sin pago.'], 422);
        }
        if ($organization->billing_state === 'vencida' && $organization->paid_until) {
            return response()->json(['message' => 'Esa organización ya pagó antes: no se le da otra prueba.'], 422);
        }
        $from = $organization->trial_ends_on && $organization->trial_ends_on->isFuture() ? $organization->trial_ends_on : now();
        $organization->forceFill(['billing_state' => 'prueba', 'plan_key' => 'prueba', 'trial_ends_on' => $from->copy()->addDays($data['days'])->toDateString(), 'delete_after' => null])->save();
        $this->audit->record('platform.trial_extend', "Alargó {$data['days']} días la prueba de {$organization->name}", $organization);

        return response()->json(['message' => 'Prueba alargada hasta el '.$organization->trial_ends_on->format('d/m/Y').'.']);
    }
}

<?php

namespace App\Support\Billing;

use App\Mail\NoticeMail;
use App\Models\BillingInvoice;
use App\Models\BillingPayment;
use App\Models\Organization;
use App\Support\Tenancy\OrgContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Comprobantes SUNAT de los pagos (S14-5): factura si la organización tiene RUC (y la pidió), boleta si
 * no. Se emiten solos al confirmarse el pago; si Mifact no responde, quedan «Pendiente de envío» y se
 * reintentan (5, 15, 60, 180 y 720 minutos). Al quedar aceptados se envían por correo con el PDF, y el
 * PDF, el XML y el CDR quedan guardados para descargarlos. Precios con IGV incluido.
 */
class Invoices
{
    public function __construct(private readonly Mifact $mifact, private readonly OrgContext $context) {}

    /** Crea el comprobante de un pago aprobado (una sola vez) y lo intenta enviar. */
    /** Con la facturación electrónica apagada no se crea ni se numera nada: se facturará desde que se active. */
    public function forPayment(BillingPayment $payment): ?BillingInvoice
    {
        if (! BillingConfig::invoicingOn()) {
            return null;
        }
        $invoice = $this->context->runForOrg($payment->org_id, function () use ($payment): BillingInvoice {
            $existing = BillingInvoice::where('payment_id', $payment->id)->where('type', '!=', 'nota_credito')->first();
            if ($existing) {
                return $existing;
            }
            $org = $this->context->runAsSystem(fn () => Organization::findOrFail($payment->org_id));
            $factura = $payment->invoice_type === 'factura' && strlen((string) $org->ruc) === 11;
            [$subtotal, $igv] = self::split((float) $payment->amount);

            return $this->create([
                'payment_id' => $payment->id,
                'type' => $factura ? 'factura' : 'boleta',
                'customer_doc_type' => $factura ? '6' : ($org->billing_dni ? '1' : '0'),
                'customer_doc' => $factura ? $org->ruc : ($org->billing_dni ?: null),
                'customer_name' => $org->billing_name ?: $org->name,
                'customer_address' => $org->billing_address,
                'customer_email' => $org->billing_email,
                'description' => "Sello de Software · Plan {$payment->plan_name} ({$payment->cycle})".($payment->period_start ? ' del '.$payment->period_start->format('d/m/Y').' al '.$payment->period_end?->format('d/m/Y') : ''),
                'subtotal' => $subtotal, 'igv' => $igv, 'total' => $payment->amount,
            ]);
        });
        $this->trySend($invoice);

        return $invoice->refresh();
    }

    /** Nota de crédito por la devolución de un pago (S14-5): anula el comprobante original por el total. */
    public function creditNote(BillingInvoice $original, string $reason): ?BillingInvoice
    {
        if (! BillingConfig::invoicingOn()) {
            return null; // la devolución queda en la bitácora; la nota se emite a mano al activar la facturación
        }
        $note = $this->context->runForOrg($original->org_id, fn () => $this->create([
            'payment_id' => $original->payment_id,
            'reference_id' => $original->id,
            'type' => 'nota_credito',
            'customer_doc_type' => $original->customer_doc_type,
            'customer_doc' => $original->customer_doc,
            'customer_name' => $original->customer_name,
            'customer_address' => $original->customer_address,
            'customer_email' => $original->customer_email,
            'description' => 'Anulación de '.$original->code().' · '.$original->description,
            'subtotal' => $original->subtotal, 'igv' => $original->igv, 'total' => $original->total,
            'reason' => mb_substr($reason, 0, 255),
        ], $original->type === 'factura' ? 'nota_factura' : 'nota_boleta'));
        $this->trySend($note);

        return $note->refresh();
    }

    /** Envía (o reenvía) a Mifact. Nunca lanza: un error deja el comprobante pendiente con el próximo intento. */
    public function trySend(BillingInvoice $invoice): void
    {
        $this->context->runForOrg($invoice->org_id, function () use ($invoice): void {
            $invoice->refresh();
            if (! in_array($invoice->status, ['pendiente', 'enviado'], true)) {
                return;
            }
            try {
                $result = $invoice->status === 'enviado' ? $this->mifact->status($invoice) + ['pdf' => null, 'xml' => null, 'cdr' => null] : $this->mifact->send($invoice, $invoice->reference_id ? BillingInvoice::find($invoice->reference_id) : null);
                $status = Mifact::STATES[$result['code']] ?? null;
                if ($status === null) {
                    throw new \RuntimeException($result['message'] ?: 'Mifact no devolvió el estado del comprobante.');
                }
                $invoice->fill(['status' => $status, 'sunat_code' => $result['code'], 'sunat_message' => mb_substr($result['message'], 0, 500), 'attempts' => $invoice->attempts + 1]);
                $invoice->next_attempt_at = $status === 'enviado' ? now()->addMinutes(15) : null;
                if (in_array($status, ['aceptado', 'observado'], true) && ! $invoice->pdf_path && ! $result['pdf']) {
                    $result = array_merge($result, $this->mifact->files($invoice));
                }
                $this->storeFiles($invoice, $result);
                $invoice->save();
            } catch (Throwable $e) {
                $delays = config('billing.mifact.retry_minutes');
                $invoice->attempts++;
                $invoice->sunat_message = mb_substr($e->getMessage(), 0, 500);
                $invoice->next_attempt_at = isset($delays[$invoice->attempts - 1]) ? now()->addMinutes($delays[$invoice->attempts - 1]) : now()->addDay();
                $invoice->save();
                Log::warning('Comprobante no enviado a Mifact', ['comprobante' => $invoice->code(), 'error' => $e->getMessage()]);
            }
            if (in_array($invoice->status, ['aceptado', 'observado'], true) && ! $invoice->emailed_at) {
                $this->email($invoice);
            }
        });
    }

    /** Los que toca reintentar ahora (comando programado). */
    public function retryDue(): int
    {
        if (! BillingConfig::invoicingOn()) {
            return 0;
        }
        $due = $this->context->runAsSystem(fn () => BillingInvoice::whereIn('status', ['pendiente', 'enviado'])
            ->where(fn ($q) => $q->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', now()))->orderBy('id')->limit(50)->get());
        foreach ($due as $invoice) {
            $this->trySend($invoice);
        }

        return $due->count();
    }

    /** Precio con IGV → [base, IGV] redondeados a céntimos (la suma da el total exacto). */
    public static function split(float $total): array
    {
        $rate = (float) config('billing.igv_percent') / 100;
        $base = round($total / (1 + $rate), 2);

        return [number_format($base, 2, '.', ''), number_format(round($total - $base, 2), 2, '.', '')];
    }

    /** Siguiente número de la serie: correlativo sin huecos ni repetidos (S14-5). */
    private function create(array $data, ?string $seriesKey = null): BillingInvoice
    {
        return DB::transaction(function () use ($data, $seriesKey): BillingInvoice {
            $m = BillingConfig::mifact();
            $series = (string) $m['series_'.($seriesKey ?? $data['type'])];
            DB::table('billing_series')->insertOrIgnore(['series' => $series, 'last_number' => max(0, (int) $m['first_number'] - 1)]);
            $row = DB::table('billing_series')->where('series', $series)->lockForUpdate()->first();
            $number = $row->last_number + 1;
            DB::table('billing_series')->where('series', $series)->update(['last_number' => $number]);

            // org_id lo pone BelongsToOrg desde el contexto (runForOrg de quien llama).
            return BillingInvoice::create($data + ['series' => $series, 'number' => $number, 'issued_on' => now()->toDateString(), 'currency' => config('billing.currency'), 'status' => 'pendiente']);
        });
    }

    private function storeFiles(BillingInvoice $invoice, array $files): void
    {
        $base = "comprobantes/{$invoice->org_id}/{$invoice->code()}";
        foreach (['pdf' => 'pdf', 'xml' => 'zip', 'cdr' => 'zip'] as $kind => $ext) {
            if (! empty($files[$kind])) {
                $path = "{$base}-{$kind}.{$ext}";
                Storage::disk('local')->put($path, $files[$kind]);
                $invoice->{"{$kind}_path"} = $path;
            }
        }
    }

    private function email(BillingInvoice $invoice): void
    {
        $to = $invoice->customer_email ?: $this->adminEmail($invoice->org_id);
        if (! $to) {
            return;
        }
        $type = BillingInvoice::TYPES[$invoice->type];
        $lines = [
            "Adjuntamos tu {$type} electrónica {$invoice->code()} por {$invoice->currency} {$invoice->total}.",
            'Estado en SUNAT: '.BillingInvoice::STATUSES[$invoice->status].'.',
            'También puedes descargar el PDF y el XML en «Plan y pagos».',
        ];
        $file = $invoice->pdf_path && Storage::disk('local')->exists($invoice->pdf_path)
            ? ['data' => Storage::disk('local')->get($invoice->pdf_path), 'name' => $invoice->code().'.pdf', 'mime' => 'application/pdf'] : null;
        try {
            Mail::to($to)->send(new NoticeMail("{$type} {$invoice->code()} · Sello de Software", "Tu {$type} electrónica", $lines, 'Ver Plan y pagos', rtrim((string) config('app.frontend_url'), '/').'/plan-y-pagos', file: $file));
            $invoice->forceFill(['emailed_at' => now()])->save();
        } catch (Throwable $e) {
            Log::warning('No se pudo enviar el comprobante por correo', ['comprobante' => $invoice->code(), 'error' => $e->getMessage()]);
        }
    }

    private function adminEmail(string $orgId): ?string
    {
        return app(Billing::class)->adminEmails($orgId)[0] ?? null;
    }
}

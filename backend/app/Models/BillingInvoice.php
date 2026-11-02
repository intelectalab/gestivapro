<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToOrg;
use Illuminate\Database\Eloquent\Model;

/** Comprobante electrónico SUNAT emitido por Mifact (factura, boleta o nota de crédito), con su PDF, XML y CDR. */
class BillingInvoice extends Model
{
    use BelongsToOrg;

    public const TYPES = ['factura' => 'Factura', 'boleta' => 'Boleta', 'nota_credito' => 'Nota de crédito'];

    public const STATUSES = ['pendiente' => 'Pendiente de envío', 'enviado' => 'En proceso en SUNAT', 'aceptado' => 'Aceptado', 'observado' => 'Aceptado con observaciones', 'rechazado' => 'Rechazado', 'anulado' => 'Anulado'];

    protected $fillable = ['payment_id', 'reference_id', 'type', 'series', 'number', 'customer_doc_type', 'customer_doc', 'customer_name', 'customer_address', 'customer_email', 'description', 'subtotal', 'igv', 'total', 'currency', 'reason', 'status', 'sunat_code', 'sunat_message', 'attempts', 'next_attempt_at', 'pdf_path', 'xml_path', 'cdr_path', 'issued_on', 'emailed_at'];

    protected function casts(): array
    {
        return ['subtotal' => 'decimal:2', 'igv' => 'decimal:2', 'total' => 'decimal:2', 'issued_on' => 'date', 'next_attempt_at' => 'datetime', 'emailed_at' => 'datetime'];
    }

    public function code(): string
    {
        return $this->series.'-'.str_pad((string) $this->number, 8, '0', STR_PAD_LEFT);
    }

    /** Código SUNAT del tipo de comprobante. */
    public function sunatType(): string
    {
        return match ($this->type) {
            'factura' => '01',
            'boleta' => '03',
            default => '07',
        };
    }
}

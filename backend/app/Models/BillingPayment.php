<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToOrg;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasOne;

/** Pago de un periodo del plan: cobro automático, pago único (Checkout Pro) o transferencia confirmada a mano. */
class BillingPayment extends Model
{
    use BelongsToOrg;

    public const KINDS = ['suscripcion' => 'Cobro automático', 'periodo' => 'Pago del periodo', 'transferencia' => 'Transferencia'];

    public const STATUSES = ['pendiente' => 'Pendiente', 'aprobado' => 'Pagado', 'rechazado' => 'Rechazado', 'reembolsado' => 'Reembolsado', 'vencido' => 'Vencido'];

    public const METHODS = ['tarjeta' => 'Tarjeta', 'yape' => 'Yape', 'saldo' => 'Saldo de Mercado Pago', 'transferencia' => 'Transferencia', 'otro' => 'Otro'];

    protected $fillable = ['kind', 'plan_key', 'plan_name', 'cycle', 'amount', 'currency', 'status', 'method', 'gateway_ref', 'gateway_payment_id', 'checkout_url', 'note', 'invoice_type', 'period_start', 'period_end', 'paid_at', 'expires_at', 'requested_by', 'confirmed_by'];

    protected function casts(): array
    {
        return ['amount' => 'decimal:2', 'period_start' => 'date', 'period_end' => 'date', 'paid_at' => 'datetime', 'expires_at' => 'datetime'];
    }

    public function invoice(): HasOne
    {
        return $this->hasOne(BillingInvoice::class, 'payment_id')->where('type', '!=', 'nota_credito');
    }
}

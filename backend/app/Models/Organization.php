<?php

namespace App\Models;

use App\Support\Ops\PlatformMode;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/** Organización: la interna (GSC), un cliente SaaS o una instalación dedicada. */
class Organization extends Model
{
    use HasFactory, HasUuids, SoftDeletes;

    public const KINDS = ['interna', 'saas', 'dedicada'];

    /** S14 · Situación del cobro de una organización SaaS. */
    public const BILLING_STATES = ['prueba' => 'Prueba gratuita', 'activa' => 'Activo', 'atrasada' => 'Pago atrasado', 'vencida' => 'Solo lectura', 'cerrada' => 'Cuenta cerrada'];

    protected $fillable = [
        'slug', 'name', 'kind', 'status', 'ruc', 'billing_name', 'billing_address', 'custom_domain', 'trial_ends_on',
        'plan_key', 'billing_state', 'billing_cycle', 'pending_plan_key', 'paid_until', 'past_due_since', 'closed_at', 'delete_after',
        'billing_email', 'billing_dni', 'mp_preapproval_id', 'mp_preapproval_status',
    ];

    protected function casts(): array
    {
        return [
            'trial_ends_on' => 'date', 'paid_until' => 'date', 'past_due_since' => 'date', 'delete_after' => 'date',
            'closed_at' => 'datetime',
        ];
    }

    public function isActive(): bool
    {
        return $this->status === 'activa';
    }

    /**
     * Solo las organizaciones SaaS pagan un plan; la interna y las dedicadas no tienen límites ni cobros.
     * S46 (OPI-01): en modo interna nadie paga, ninguna cuenta queda en solo lectura y todas usan «Uso interno».
     */
    public function isBilled(): bool
    {
        return $this->kind === 'saas' && ! PlatformMode::isInternal();
    }

    /** S14-2, S14-4, S14-6: se puede ver y exportar, pero no crear ni cambiar nada. */
    public function isReadOnly(): bool
    {
        // S46 (OPI-01): una cuenta que su cliente cerró sigue en solo lectura aunque la instalación pase a uso interno.
        if ($this->kind === 'saas' && $this->billing_state === 'cerrada') {
            return true;
        }

        return $this->isBilled() && $this->billing_state === 'vencida';
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class, 'plan_key', 'key');
    }

    public function memberships(): HasMany
    {
        return $this->hasMany(Membership::class, 'org_id');
    }
}

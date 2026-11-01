<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToOrg;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Puerta de calidad de una fase: manual (la aprueba una persona), automática o de seguridad. */
class LifecycleGate extends Model
{
    use BelongsToOrg;

    public const KINDS = ['manual', 'auto', 'security'];

    protected $fillable = ['phase_id', 'kind', 'check_key', 'name', 'position', 'approved_by', 'approved_at'];

    protected function casts(): array
    {
        return ['approved_at' => 'datetime'];
    }

    public function phase(): BelongsTo
    {
        return $this->belongsTo(LifecyclePhase::class, 'phase_id');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }
}

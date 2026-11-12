<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToOrg;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** S29 (ENT-03, RN-165): excepción que deja pasar un control de una entrega o de una versión, con vencimiento. */
class GateException extends Model
{
    use BelongsToOrg;

    public const RISKS = ['bajo' => 'Bajo', 'medio' => 'Medio', 'alto' => 'Alto'];

    protected $fillable = ['project_id', 'delivery_id', 'version_id', 'control', 'reason', 'owner_id', 'residual_risk', 'expires_on', 'status', 'created_by', 'issue_id'];

    protected function casts(): array
    {
        return ['expires_on' => 'date'];
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}

<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToOrg;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** S29 (ENT-03, RN-164): aprobación o rechazo de un expediente para un commit. Un commit nuevo la anula. */
class DeliveryApproval extends Model
{
    use BelongsToOrg;

    public const UPDATED_AT = null;

    protected $fillable = ['delivery_id', 'head_sha', 'user_id', 'decision', 'reason', 'evidence', 'evidence_hash', 'revoked_at', 'revoked_reason'];

    protected function casts(): array
    {
        return ['evidence' => 'array', 'revoked_at' => 'datetime'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}

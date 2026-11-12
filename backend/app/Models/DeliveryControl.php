<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToOrg;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** S28 (ENT-02): resultado de un control del expediente para un commit. */
class DeliveryControl extends Model
{
    use BelongsToOrg;

    protected $fillable = ['delivery_id', 'head_sha', 'control', 'result', 'detail', 'evidence', 'manual', 'decided_by', 'reason'];

    protected function casts(): array
    {
        return ['evidence' => 'array', 'manual' => 'boolean'];
    }

    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }
}

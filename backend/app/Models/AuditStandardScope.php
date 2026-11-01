<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToOrg;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Norma incluida en una auditoría, con el nivel elegido (ASVS 1, 2 o 3). */
class AuditStandardScope extends Model
{
    use BelongsToOrg;

    public $timestamps = false;

    protected $fillable = ['audit_id', 'standard_id', 'level'];

    public function standard(): BelongsTo
    {
        return $this->belongsTo(AuditStandard::class, 'standard_id');
    }
}

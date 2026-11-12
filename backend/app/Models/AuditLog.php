<?php

namespace App\Models;

use App\Support\Tenancy\OrgScope;
use Illuminate\Database\Eloquent\Attributes\ScopedBy;
use Illuminate\Database\Eloquent\Model;

/** Fila de la bitácora. Solo se crea; la base rechaza cambios y borrados. Desde S26 va encadenada (ver AuditChain). */
#[ScopedBy(OrgScope::class)]
class AuditLog extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['org_id', 'user_id', 'action', 'subject_type', 'subject_id', 'summary', 'before', 'after', 'ip', 'user_agent'];

    protected function casts(): array
    {
        return ['before' => 'array', 'after' => 'array', 'seq' => 'integer'];
    }
}

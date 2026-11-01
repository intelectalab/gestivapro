<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToOrg;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Informe emitido (S11-4): PDF guardado con su huella SHA-256 y el enlace del QR. La base impide
 * cambiar lo emitido o borrarlo; solo pasa a «reemplazado» (hay versión nueva) o «revocado».
 */
class AuditReport extends Model
{
    use BelongsToOrg;

    public const STATUSES = ['vigente' => 'Vigente', 'vencido' => 'Vencido', 'reemplazado' => 'Reemplazado', 'revocado' => 'Revocado'];

    protected $fillable = ['audit_id', 'version', 'token', 'sha256', 'path', 'snapshot', 'score', 'score_label', 'verdict', 'issued_by', 'issued_by_name', 'issued_at', 'valid_until', 'status', 'revoked_at', 'revoke_reason', 'revoked_by'];

    protected $hidden = ['token', 'path'];

    protected function casts(): array
    {
        return ['snapshot' => 'array', 'score' => 'float', 'issued_at' => 'datetime', 'valid_until' => 'date', 'revoked_at' => 'datetime'];
    }

    public function audit(): BelongsTo
    {
        return $this->belongsTo(Audit::class);
    }

    /** Estado que ve quien verifica: vigente, vencido, reemplazado o revocado. */
    public function publicState(): string
    {
        if ($this->status !== 'vigente') {
            return $this->status;
        }

        return $this->valid_until->copy()->endOfDay()->isPast() ? 'vencido' : 'vigente';
    }
}

<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToOrg;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** S37 · B: veredicto de una incidencia terminada; A: cobertura de un requisito. Nunca cambia la incidencia sola. */
class AiVerificationItem extends Model
{
    use BelongsToOrg;

    protected $fillable = ['verification_id', 'issue_id', 'verdict', 'criteria', 'note', 'review', 'reviewed_by', 'reviewed_at', 'agreement', 'agreement_note', 'agreement_by', 'agreement_at', 'evidence_hash', 'evidence_files', 'missing', 'reused'];

    protected function casts(): array
    {
        return ['criteria' => 'array', 'reviewed_at' => 'datetime', 'agreement_at' => 'datetime', 'evidence_files' => 'array', 'reused' => 'boolean'];
    }

    public function verification(): BelongsTo
    {
        return $this->belongsTo(AiVerification::class, 'verification_id');
    }

    public function issue(): BelongsTo
    {
        return $this->belongsTo(Issue::class);
    }
}

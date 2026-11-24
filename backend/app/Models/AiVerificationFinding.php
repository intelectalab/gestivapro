<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToOrg;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** S37 · A: observación de la revisión completa. Solo una persona la confirma, la descarta o la convierte. */
class AiVerificationFinding extends Model
{
    use BelongsToOrg;

    protected $fillable = ['verification_id', 'part', 'kind', 'severity', 'certainty', 'requirement', 'file', 'line', 'evidence', 'reproduction', 'suggested_test', 'status', 'decided_by', 'decision_note', 'issue_id', 'case_id'];

    public function verification(): BelongsTo
    {
        return $this->belongsTo(AiVerification::class, 'verification_id');
    }
}

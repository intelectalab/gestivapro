<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToOrg;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * S37 · A: observación de la revisión completa; S38: también la opinión sobre un hallazgo real (finding_id) y la segunda
 * opinión del revisor cruzado. Solo una persona la confirma, la descarta o la convierte: nunca cambia el hallazgo.
 */
class AiVerificationFinding extends Model
{
    use BelongsToOrg;

    protected $fillable = ['verification_id', 'part', 'kind', 'severity', 'certainty', 'requirement', 'file', 'line', 'evidence', 'reproduction', 'suggested_test', 'status', 'decided_by', 'decision_note', 'issue_id', 'case_id', 'finding_id', 'finding_sha', 'ai_verdict', 'second_opinion', 'consensus', 'found_by'];

    protected function casts(): array
    {
        return ['second_opinion' => 'array', 'found_by' => 'array'];
    }

    public function finding(): BelongsTo
    {
        return $this->belongsTo(Finding::class);
    }

    public function verification(): BelongsTo
    {
        return $this->belongsTo(AiVerification::class, 'verification_id');
    }
}

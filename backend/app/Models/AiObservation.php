<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToOrg;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** S30 (SUP-02, SUP-03): una observación del supervisor IA. Solo una persona la confirma o la descarta. */
class AiObservation extends Model
{
    use BelongsToOrg;

    protected $fillable = ['evaluation_id', 'delivery_id', 'head_sha', 'kind', 'severity', 'certainty', 'requirement', 'file', 'line', 'evidence', 'reproduction', 'suggested_test', 'status', 'decided_by', 'decision_note', 'issue_id', 'case_id', 'found_by', 'second_opinion', 'consensus'];

    protected function casts(): array
    {
        return ['found_by' => 'array', 'second_opinion' => 'array'];
    }

    public function evaluation(): BelongsTo
    {
        return $this->belongsTo(AiEvaluation::class, 'evaluation_id');
    }
}

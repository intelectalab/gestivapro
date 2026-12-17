<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToOrg;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** S29 (PRU-02, S29-1): un criterio de aceptación con su propio número, para ligarle casos de prueba. */
class AcceptanceCriterion extends Model
{
    use BelongsToOrg;

    protected $table = 'acceptance_criteria';

    protected $fillable = ['issue_id', 'position', 'text', 'done', 'manual_note', 'manual_by', 'manual_at', 'retired_at'];

    protected function casts(): array
    {
        return ['done' => 'boolean', 'manual_at' => 'datetime', 'retired_at' => 'datetime'];
    }

    public function issue(): BelongsTo
    {
        return $this->belongsTo(Issue::class);
    }
}

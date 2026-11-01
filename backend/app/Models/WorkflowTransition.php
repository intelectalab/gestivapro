<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToOrg;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Regla de una transición: requiere aprobación o criterios cumplidos. */
class WorkflowTransition extends Model
{
    use BelongsToOrg;

    public const RULES = ['approval', 'criteria'];

    protected $fillable = ['project_id', 'from_state_id', 'to_state_id', 'rule'];

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }
}

<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToOrg;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Riesgo del proyecto: probabilidad × impacto (1–5), responsable, mitigación y estado. */
class Risk extends Model
{
    use BelongsToOrg;

    protected $fillable = ['project_id', 'title', 'description', 'probability', 'impact', 'status', 'mitigation', 'owner_id', 'finding_id', 'created_by'];

    protected function casts(): array
    {
        return ['probability' => 'integer', 'impact' => 'integer'];
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    public function score(): int
    {
        return $this->probability * $this->impact;
    }
}

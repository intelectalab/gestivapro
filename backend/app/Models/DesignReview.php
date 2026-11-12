<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToOrg;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** S34b (ARQ-01): revisión de diseño de un expediente (amenazas, datos, permisos, migración y vuelta atrás). */
class DesignReview extends Model
{
    use BelongsToOrg;

    protected $fillable = ['delivery_id', 'threats', 'data', 'permissions', 'migration', 'rollback', 'status', 'decision_note', 'created_by', 'decided_by', 'decided_at', 'head_sha'];

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    protected function casts(): array
    {
        return ['decided_at' => 'datetime'];
    }
}

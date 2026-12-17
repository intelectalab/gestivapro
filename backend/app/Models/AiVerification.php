<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToOrg;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** S37 · Una corrida de verificación con IA: «avance» (B), «completa» (A) o (S38-2) «hallazgos». */
class AiVerification extends Model
{
    use BelongsToOrg;

    public const KINDS = ['avance', 'completa', 'hallazgos', 'kit'];

    protected $fillable = ['project_id', 'kind', 'status', 'scope', 'scan_job_id', 'estimate_tokens', 'estimate_usd', 'parts_total', 'parts_done', 'tokens_used', 'parts_received', 'runner_done', 'commit_sha', 'summary', 'error', 'requested_by', 'started_at', 'finished_at'];

    protected function casts(): array
    {
        return ['scope' => 'array', 'summary' => 'array', 'parts_received' => 'array', 'runner_done' => 'boolean', 'estimate_usd' => 'float', 'started_at' => 'datetime', 'finished_at' => 'datetime'];
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(AiVerificationItem::class, 'verification_id');
    }

    public function findings(): HasMany
    {
        return $this->hasMany(AiVerificationFinding::class, 'verification_id');
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function isOpen(): bool
    {
        return in_array($this->status, ['en_cola', 'corriendo'], true);
    }
}

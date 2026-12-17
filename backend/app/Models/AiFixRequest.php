<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToOrg;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * S50 (COR-01, COR-02, RN-234) · Corrección pedida a la IA: de qué hallazgo u observación, quién la pidió, con qué IA, la
 * rama gestiva/correccion-… y el pull request que abrió. Nada se fusiona solo: lo aprueba una persona distinta.
 */
class AiFixRequest extends Model
{
    use BelongsToOrg;

    public const STATUSES = ['pedida' => 'Pedida', 'pr_abierto' => 'PR abierto', 'fusionada' => 'Fusionada', 'cerrada' => 'Cerrada sin fusionar', 'fallida' => 'Fallida'];

    /** En curso: no se puede pedir otra para el mismo hallazgo u observación. */
    public const ACTIVE = ['pedida', 'pr_abierto'];

    public const SOURCES = ['hallazgo', 'observacion', 'verificacion'];

    protected $fillable = ['project_id', 'repository_id', 'source_kind', 'source_id', 'finding_id', 'requested_by', 'reviewer_id', 'ai_provider', 'ai_model', 'status', 'title', 'summary',
        'risks', 'test_plan', 'files', 'lines_changed', 'branch', 'pr_number', 'pr_url', 'input_tokens', 'output_tokens', 'error', 'close_reason', 'learned', 'defect_pattern_id', 'closed_by',
        'merged_at', 'closed_at'];

    protected function casts(): array
    {
        return ['files' => 'array', 'learned' => 'boolean', 'merged_at' => 'datetime', 'closed_at' => 'datetime'];
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function repository(): BelongsTo
    {
        return $this->belongsTo(Repository::class);
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }
}

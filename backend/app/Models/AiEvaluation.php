<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToOrg;
use Illuminate\Database\Eloquent\Model;

/** S30 (SUP-01): una llamada a la IA, con su consumo. Entradas y salidas se borran a los 90 días. */
class AiEvaluation extends Model
{
    use BelongsToOrg;

    public const UPDATED_AT = null;

    protected $fillable = ['project_id', 'delivery_id', 'usage', 'provider', 'model', 'prompt_hash', 'head_sha', 'independent', 'input_tokens', 'output_tokens', 'duration_ms', 'status', 'economic', 'input', 'output', 'error', 'user_id', 'purged_at'];

    protected $hidden = ['input'];

    protected function casts(): array
    {
        return ['output' => 'array', 'independent' => 'boolean', 'purged_at' => 'datetime'];
    }
}

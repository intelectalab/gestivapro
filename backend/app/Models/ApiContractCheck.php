<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToOrg;
use Illuminate\Database\Eloquent\Model;

/** S34b (ARQ-01, DT-20): cambios del OpenAPI entre la rama base y el PR que calculó oasdiff en el CI. */
class ApiContractCheck extends Model
{
    use BelongsToOrg;

    public const UPDATED_AT = null;

    protected $fillable = ['project_id', 'commit_sha', 'pr_number', 'breaking', 'changes', 'ci_token_id'];

    protected function casts(): array
    {
        return ['changes' => 'array', 'breaking' => 'integer', 'pr_number' => 'integer'];
    }
}

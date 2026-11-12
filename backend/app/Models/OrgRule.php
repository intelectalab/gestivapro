<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToOrg;
use Illuminate\Database\Eloquent\Model;

/** S34b (LEC-02, RN-211): regla Opengrep propia con sus casos; el runner solo usa las activas de la organización del trabajo. */
class OrgRule extends Model
{
    use BelongsToOrg;

    protected $fillable = ['pattern_id', 'engine', 'rule_id', 'version', 'language', 'body', 'positive_cases', 'negative_cases', 'test_status', 'test_detail', 'tested_at', 'status', 'approved_by', 'approved_at', 'created_by'];

    protected function casts(): array
    {
        return ['positive_cases' => 'array', 'negative_cases' => 'array', 'tested_at' => 'datetime', 'approved_at' => 'datetime', 'version' => 'integer'];
    }
}

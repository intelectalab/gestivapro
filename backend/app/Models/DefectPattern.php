<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToOrg;
use Illuminate\Database\Eloquent\Model;

/** S34b (LEC-01, RN-210): un defecto de la biblioteca de la organización (borrador o curado). Nunca se comparte entre organizaciones. */
class DefectPattern extends Model
{
    use BelongsToOrg;

    protected $fillable = ['title', 'root_cause', 'pattern', 'technology', 'impact', 'fix', 'regression_test', 'lesson', 'source_kind', 'source_id', 'source_project_id', 'status', 'curated_by', 'curated_at', 'created_by'];

    protected function casts(): array
    {
        return ['curated_at' => 'datetime'];
    }
}

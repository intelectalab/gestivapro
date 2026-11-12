<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToOrg;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** S34 (IAS-02 e IAS-04, RN-203): una ejecución de pruebas de IA con sus versiones, su porcentaje y si es una regresión. */
class AiTestRun extends Model
{
    use BelongsToOrg;

    public const UPDATED_AT = null;

    protected $fillable = ['asset_id', 'scan_job_id', 'dataset_id', 'dataset_version', 'environment', 'model_label', 'prompt_version', 'config_sha256', 'cases', 'results', 'status', 'total', 'passed', 'unverified', 'pass_pct', 'previous_run_id', 'regression', 'prod_reason', 'requested_by', 'finished_at'];

    protected function casts(): array
    {
        return ['cases' => 'array', 'results' => 'array', 'regression' => 'boolean', 'pass_pct' => 'float', 'finished_at' => 'datetime'];
    }

    public function dataset(): BelongsTo
    {
        return $this->belongsTo(AiDataset::class, 'dataset_id');
    }
}

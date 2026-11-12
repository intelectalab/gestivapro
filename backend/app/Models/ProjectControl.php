<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToOrg;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** S31 (PEN-01, RN-190): un control de la matriz del proyecto. Vale 180 días; vencido, vuelve a «no evaluado». */
class ProjectControl extends Model
{
    use BelongsToOrg;

    public const RESULTS = ['cumple' => 'Cumple', 'no_cumple' => 'No cumple', 'no_evaluado' => 'No evaluado', 'no_aplica' => 'No aplica'];

    public const METHODS = ['automatico' => 'Automático', 'guiado' => 'Guiado', 'manual' => 'Manual'];

    protected $fillable = ['project_id', 'control_id', 'applicable', 'na_reason', 'method', 'result', 'evidence', 'owner_id', 'evaluated_by', 'evaluated_at', 'commit_sha', 'expires_on'];

    protected function casts(): array
    {
        return ['applicable' => 'boolean', 'evaluated_at' => 'datetime', 'expires_on' => 'date'];
    }

    public function control(): BelongsTo
    {
        return $this->belongsTo(AuditControl::class, 'control_id');
    }

    /** El resultado vigente: un control vencido cuenta como «no evaluado». */
    public function currentResult(): string
    {
        if (! $this->applicable) {
            return 'no_aplica';
        }

        return $this->expires_on !== null && $this->expires_on->isPast() ? 'no_evaluado' : $this->result;
    }
}

<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToOrg;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Resultado de un control en una auditoría. Sin fila = pendiente. */
class AuditResult extends Model
{
    use BelongsToOrg;

    public const RESULTS = ['cumple' => 'Cumple', 'parcial' => 'Parcial', 'no_cumple' => 'No cumple', 'no_aplica' => 'No aplica'];

    public $timestamps = false;

    protected $fillable = ['audit_id', 'control_id', 'result', 'evidence', 'file_id', 'evaluated_by', 'evaluated_at'];

    protected function casts(): array
    {
        return ['evaluated_at' => 'datetime'];
    }

    public function control(): BelongsTo
    {
        return $this->belongsTo(AuditControl::class, 'control_id');
    }

    public function file(): BelongsTo
    {
        return $this->belongsTo(ProjectFile::class, 'file_id');
    }
}

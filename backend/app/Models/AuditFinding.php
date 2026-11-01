<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToOrg;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Hallazgo en una auditoría: si entra al informe y, si es de pentest, su re-test y evidencia. */
class AuditFinding extends Model
{
    use BelongsToOrg;

    public const RETESTS = ['no_iniciado' => 'No iniciado', 'pendiente' => 'Pendiente', 'corregido' => 'Corregido', 'no_corregido' => 'No corregido'];

    protected $fillable = ['audit_id', 'finding_id', 'included', 'pentest', 'retest', 'file_id', 'created_by'];

    protected function casts(): array
    {
        return ['included' => 'boolean', 'pentest' => 'boolean'];
    }

    public function finding(): BelongsTo
    {
        return $this->belongsTo(Finding::class);
    }

    public function file(): BelongsTo
    {
        return $this->belongsTo(ProjectFile::class, 'file_id');
    }
}

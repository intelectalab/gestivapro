<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToOrg;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Modelo de amenazas del proyecto (S13-6): amenazas STRIDE con su control y riesgo residual; lo aprueba el Líder. */
class ThreatModel extends Model
{
    use BelongsToOrg;

    public const CATEGORIES = ['S' => 'Suplantación', 'T' => 'Manipulación', 'R' => 'Repudio', 'I' => 'Divulgación de información', 'D' => 'Denegación de servicio', 'E' => 'Elevación de privilegios'];

    public const RESIDUALS = ['baja' => 'Bajo', 'media' => 'Medio', 'alta' => 'Alto'];

    protected $fillable = ['project_id', 'status', 'doc_page_id', 'scope', 'approved_by', 'approved_at', 'updated_by'];

    protected function casts(): array
    {
        return ['approved_at' => 'datetime'];
    }

    public function threats(): HasMany
    {
        return $this->hasMany(Threat::class, 'model_id')->orderBy('category')->orderBy('sort')->orderBy('id');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function isApproved(): bool
    {
        return $this->status === 'aprobado' && $this->approved_at !== null;
    }

    /** Cualquier cambio después de aprobar lo devuelve a borrador (S13-6). */
    public function backToDraft(?User $by): void
    {
        $this->forceFill(['status' => 'borrador', 'approved_by' => null, 'approved_at' => null, 'updated_by' => $by?->id])->save();
    }
}

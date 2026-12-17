<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToOrg;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * S49 (IAJ-02) · Perfil de evaluación con IA de la organización: qué análisis, con qué IA principal (vacío = el supervisor
 * IA), qué otras IA (hasta 6), en modo revisión o en paralelo con votación (S42) y un enfoque opcional. Los de fábrica
 * («Rápida» y «Auditoría», DT-21) se pueden editar.
 */
class AiEvalProfile extends Model
{
    use BelongsToOrg;

    /** Tipo de análisis del perfil => nombre en pantalla. «pantallas» es la revisión completa con enfoque en pantallas. */
    public const KINDS = ['kit' => 'Avance del kit', 'completa' => 'Revisión completa', 'hallazgos' => 'Revisión de hallazgos', 'pantallas' => 'Revisión de pantallas'];

    protected $fillable = ['name', 'kind', 'main_reviewer_id', 'reviewer_ids', 'mode', 'ai_count', 'note', 'preset', 'updated_by'];

    protected function casts(): array
    {
        return ['reviewer_ids' => 'array', 'ai_count' => 'integer'];
    }

    public function mainReviewer(): BelongsTo
    {
        return $this->belongsTo(AiReviewer::class, 'main_reviewer_id');
    }

    public function schedules(): HasMany
    {
        return $this->hasMany(AiEvalSchedule::class, 'profile_id');
    }
}

<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToOrg;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * S49 (IAJ-02) · Cuándo corre un perfil de evaluación en un proyecto: a mano, cada día o una vez por semana (día y hora de
 * Lima; de fábrica a las 02:00, ajuste evaluacion_horario). Guarda cómo le fue la última vez.
 */
class AiEvalSchedule extends Model
{
    use BelongsToOrg;

    public const FREQUENCIES = ['manual', 'diaria', 'semanal'];

    public const TIMEZONE = 'America/Lima';

    protected $fillable = ['project_id', 'profile_id', 'frequency', 'weekday', 'time', 'next_run_at', 'last_run_at', 'last_status', 'last_message', 'last_verification_id', 'updated_by', 'pending_since'];

    protected function casts(): array
    {
        return ['next_run_at' => 'datetime', 'last_run_at' => 'datetime', 'pending_since' => 'datetime', 'weekday' => 'integer'];
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function profile(): BelongsTo
    {
        return $this->belongsTo(AiEvalProfile::class, 'profile_id');
    }
}

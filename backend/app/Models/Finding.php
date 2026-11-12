<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToOrg;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Hallazgo consolidado: uno por activo y huella, aunque lo vean varios escaneos o motores. */
class Finding extends Model
{
    use BelongsToOrg;

    public const LEVELS = ['critica', 'alta', 'media', 'baja'];

    /** Estados (S5-2). «Abiertos» = los que todavía cuentan para el Estándar y el semáforo. */
    public const STATUSES = ['nuevo' => 'Nuevo', 'en_correccion' => 'En corrección', 'corregido' => 'Corregido (por verificar)', 'cerrado' => 'Cerrado', 'falso_positivo' => 'Falso positivo', 'riesgo_aceptado' => 'Riesgo aceptado'];

    public const OPEN = ['nuevo', 'en_correccion', 'corregido'];

    public const LEVELS_NAMES = ['critica' => 'Crítica', 'alta' => 'Alta', 'media' => 'Media', 'baja' => 'Baja'];

    protected $fillable = ['project_id', 'asset_id', 'fingerprint', 'title', 'category', 'engine', 'rule_id', 'cwe', 'cve', 'package', 'package_version', 'fixed_version', 'cvss', 'severity', 'priority', 'priority_reason', 'status', 'file', 'line', 'location', 'snippet', 'description', 'first_seen_job_id', 'last_seen_job_id', 'first_seen_at', 'last_seen_at', 'closed_at', 'reopened_count', 'assignee_id', 'due_on', 'issue_id', 'decision_reason', 'decision_expires_on', 'decided_by', 'decided_at', 'fixed_at', 'snippet_purged_at'];

    protected function casts(): array
    {
        return ['cvss' => 'float', 'first_seen_at' => 'datetime', 'last_seen_at' => 'datetime', 'closed_at' => 'datetime', 'due_on' => 'date', 'decision_expires_on' => 'date', 'decided_at' => 'datetime', 'fixed_at' => 'datetime', 'snippet_purged_at' => 'datetime'];
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function asset(): BelongsTo
    {
        return $this->belongsTo(SecAsset::class, 'asset_id');
    }

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assignee_id');
    }

    public function issue(): BelongsTo
    {
        return $this->belongsTo(Issue::class);
    }

    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    public function isOpen(): bool
    {
        return in_array($this->status, self::OPEN, true);
    }
}

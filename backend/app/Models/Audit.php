<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToOrg;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Auditoría formal de un proyecto (S11-2): alcance, normas, auditor y revisor; termina en un informe. */
class Audit extends Model
{
    use BelongsToOrg;

    public const STATUSES = ['planificada' => 'Planificada', 'en_ejecucion' => 'En ejecución', 'en_revision' => 'En revisión', 'emitida' => 'Emitida', 'revocada' => 'Revocada'];

    public const VERDICTS = ['aprobado' => 'Aprobado', 'observaciones' => 'Con observaciones', 'no_aprobado' => 'No aprobado'];

    protected $fillable = ['project_id', 'code', 'title', 'client_name', 'provider_name', 'auditor_id', 'reviewer_id', 'status', 'asset_ids', 'version_id', 'scope', 'out_of_scope', 'visible_to_client', 'summary', 'review_note', 'created_by', 'started_at', 'submitted_at'];

    protected function casts(): array
    {
        return ['asset_ids' => 'array', 'visible_to_client' => 'boolean', 'started_at' => 'datetime', 'submitted_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        // S12: el proveedor escrito en la auditoría se une a su ficha (por nombre normalizado).
        static::saving(function (Audit $audit) {
            if ($audit->isDirty('provider_name')) {
                $audit->vendor_id = Vendor::resolve($audit->provider_name)?->id;
            }
        });
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class);
    }

    public function auditor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'auditor_id');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewer_id');
    }

    public function version(): BelongsTo
    {
        return $this->belongsTo(Version::class);
    }

    public function scopes(): HasMany
    {
        return $this->hasMany(AuditStandardScope::class);
    }

    public function results(): HasMany
    {
        return $this->hasMany(AuditResult::class);
    }

    public function reports(): HasMany
    {
        return $this->hasMany(AuditReport::class)->orderByDesc('version');
    }

    /** El informe que vale hoy: el vigente o, si se revocó, el revocado. */
    public function currentReport(): ?AuditReport
    {
        return AuditReport::where('audit_id', $this->id)->where('status', '!=', 'reemplazado')->orderByDesc('version')->first();
    }

    /** Solo se evalúa y se cambia el alcance mientras está planificada o en ejecución. */
    public function isEditable(): bool
    {
        return in_array($this->status, ['planificada', 'en_ejecucion'], true);
    }
}

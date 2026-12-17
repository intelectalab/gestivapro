<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToOrg;
use App\Support\Testing\Criteria;
use App\Support\Trash\RecordsDeleter;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/** Incidencia (historia, tarea, bug…) de un proyecto. Su clave es «CLAVE-número», por ejemplo PCL-87. */
class Issue extends Model
{
    use BelongsToOrg, RecordsDeleter, SoftDeletes;

    public const PRIORITIES = ['critica', 'alta', 'media', 'baja'];

    protected $fillable = ['project_id', 'number', 'type_id', 'title', 'description', 'acceptance_criteria', 'status_id', 'priority', 'assignee_id', 'reporter_id', 'sprint_id', 'parent_id', 'component_id', 'points', 'due_on', 'custom_values', 'rank', 'version_id', 'start_on', 'estimate_hours', 'is_milestone', 'date_locked', 'progress', 'kit_code', 'kit_status', 'kit_needs_review'];

    protected function casts(): array
    {
        return [
            'acceptance_criteria' => 'array',
            'custom_values' => 'array',
            'due_on' => 'date',
            'start_on' => 'date',
            'estimate_hours' => 'float',
            'approved_at' => 'datetime',
            'resolved_at' => 'datetime',
            'rank' => 'float',
            'is_milestone' => 'boolean',
            'date_locked' => 'boolean',
            'kit_needs_review' => 'boolean',
            'progress' => 'integer',
            'row_version' => 'integer',
        ];
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function type(): BelongsTo
    {
        return $this->belongsTo(IssueType::class, 'type_id');
    }

    public function status(): BelongsTo
    {
        return $this->belongsTo(WorkflowState::class, 'status_id');
    }

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assignee_id');
    }

    public function reporter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reporter_id');
    }

    public function sprint(): BelongsTo
    {
        return $this->belongsTo(Sprint::class);
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(Issue::class, 'parent_id');
    }

    public function subtasks(): HasMany
    {
        return $this->hasMany(Issue::class, 'parent_id')->orderBy('number');
    }

    public function component(): BelongsTo
    {
        return $this->belongsTo(Component::class);
    }

    public function labels(): BelongsToMany
    {
        return $this->belongsToMany(Label::class, 'issue_labels')->withPivot('org_id');
    }

    public function comments(): HasMany
    {
        return $this->hasMany(IssueComment::class)->orderBy('id');
    }

    /** S37: criterios de aceptación en orden (los usa la verificación con IA). S46: sin los retirados del kit. */
    public function criteria(): HasMany
    {
        return $this->hasMany(AcceptanceCriterion::class)->whereNull('retired_at')->orderBy('position');
    }

    public function version(): BelongsTo
    {
        return $this->belongsTo(Version::class);
    }

    /** Requisitos (incidencias de tipo Requisito) que esta incidencia cubre. */
    public function requirements(): BelongsToMany
    {
        return $this->belongsToMany(Issue::class, 'issue_requirements', 'issue_id', 'requirement_id')->withPivot('org_id');
    }

    /** Incidencias que cubren este requisito. */
    public function coveredBy(): BelongsToMany
    {
        return $this->belongsToMany(Issue::class, 'issue_requirements', 'requirement_id', 'issue_id')->withPivot('org_id');
    }

    public function codeLinks(): HasMany
    {
        return $this->hasMany(IssueCodeLink::class);
    }

    public function key(): string
    {
        return $this->project->key.'-'.$this->number;
    }

    /** S29 (S29-1): al guardar, cada criterio de la lista queda con su número en acceptance_criteria. */
    protected static function booted(): void
    {
        // S32 (S32-4, RN-134): cada cambio de fechas sube la versión de la fila, la guarde quien la guarde.
        static::updating(function (Issue $issue): void {
            if ($issue->isDirty(['start_on', 'due_on']) && ! $issue->isDirty('row_version')) {
                $issue->row_version = (int) $issue->getOriginal('row_version') + 1;
            }
        });
        static::saved(function (Issue $issue): void {
            if ($issue->wasChanged('acceptance_criteria') || $issue->wasRecentlyCreated) {
                Criteria::sync($issue);
            }
        });
    }

    /** Todos los criterios de aceptación marcados (sin criterios = cumplido). */
    public function criteriaMet(): bool
    {
        return collect($this->acceptance_criteria ?? [])->every(fn (array $c): bool => (bool) ($c['done'] ?? false));
    }
}
